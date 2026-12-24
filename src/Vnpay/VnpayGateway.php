<?php

namespace VnPayments\Vnpay;

use DateTimeInterface;
use DateTimeZone;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;
use VnPayments\Data\PaymentLink;
use VnPayments\Data\PaymentRequest;
use VnPayments\Data\PaymentResult;
use VnPayments\Data\RefundResult;
use VnPayments\Enums\IpnOutcome;
use VnPayments\Enums\PaymentStatus;
use VnPayments\Exceptions\ConfigurationException;
use VnPayments\Exceptions\InvalidSignatureException;
use VnPayments\Exceptions\PaymentException;

final readonly class VnpayGateway
{
    private const VERSION = '2.1.0';

    private const TIMEZONE = 'Asia/Ho_Chi_Minh';

    private string $tmnCode;

    private VnpaySignature $signature;

    private VnpayDiagnostics $diagnostics;

    /** @param  array<string, mixed>  $config */
    public function __construct(#[SensitiveParameter] private array $config, private Http $http)
    {
        $secret = ConfigurationException::check('vnpay.hash_secret', $config['hash_secret'] ?? null);

        $this->tmnCode = ConfigurationException::check('vnpay.tmn_code', $config['tmn_code'] ?? null);
        $this->signature = new VnpaySignature($secret);
        $this->diagnostics = new VnpayDiagnostics($this->tmnCode, $secret);
    }

    public function createPayment(PaymentRequest $payment): PaymentLink
    {
        $createdAt = Date::now(self::TIMEZONE)->toDateTimeImmutable();
        $minutes = max(1, (int) ($this->config['expire_minutes'] ?? 15));

        $params = array_filter([
            'vnp_Version' => self::VERSION,
            'vnp_Command' => 'pay',
            'vnp_TmnCode' => $this->tmnCode,
            'vnp_Amount' => (string) ($payment->amount * 100),
            'vnp_CreateDate' => $createdAt->format('YmdHis'),
            'vnp_ExpireDate' => $createdAt->modify("+{$minutes} minutes")->format('YmdHis'),
            'vnp_CurrCode' => 'VND',
            'vnp_IpAddr' => $this->ip($payment->ipAddress),
            'vnp_Locale' => 'vn',
            'vnp_OrderInfo' => $this->plainText($payment->description),
            'vnp_OrderType' => 'other',
            'vnp_ReturnUrl' => $payment->returnUrl
                ?? ConfigurationException::check('vnpay.return_url', $this->config['return_url'] ?? null),
            'vnp_TxnRef' => $payment->orderId,
            ...$payment->extra,
        ], fn ($value) => $value !== '');

        $query = VnpaySignature::canonical($params).'&vnp_SecureHash='.$this->signature->sign($params);

        return new PaymentLink($this->config['payment_url'].'?'.$query, $payment->orderId, $createdAt, $params);
    }

    /**
     * Kiểm tra dữ liệu VNPay gửi về, dùng cho cả IPN và return URL.
     *
     * @param  Request|array<string, mixed>  $input
     *
     * @throws InvalidSignatureException
     */
    public function verify(Request|array $input): PaymentResult
    {
        $params = $input instanceof Request ? $this->rawQuery($input) : $input;

        if (! $this->signature->matches($params)) {
            throw new InvalidSignatureException('VNPay', $this->diagnostics->explain($params));
        }

        return $this->toResult($params, $params['vnp_ResponseCode'] ?? '');
    }

    /**
     * Xử lý trọn một lần gọi IPN và trả đúng RspCode mà VNPay yêu cầu.
     *
     * VNPay gọi lại nếu nhận 01, 04, 97, 99, nên $handler phải chịu được việc bị gọi nhiều lần.
     *
     * @param  callable(PaymentResult): IpnOutcome  $handler
     */
    public function handleIpn(Request $request, callable $handler): JsonResponse
    {
        try {
            [$code, $message] = $this->ipnReply($handler($this->verify($request)));
        } catch (InvalidSignatureException $e) {
            logger()->warning($e->getMessage());
            [$code, $message] = ['97', 'Invalid signature'];
        } catch (Throwable $e) {
            report($e);
            [$code, $message] = ['99', 'Unknown error'];
        }

        return new JsonResponse(['RspCode' => $code, 'Message' => $message]);
    }

    /**
     * Hỏi VNPay kết quả giao dịch, dùng khi IPN không tới.
     *
     * @param  DateTimeInterface  $createdAt  PaymentLink::$createdAt đã lưu lúc tạo link.
     */
    public function query(string $orderId, DateTimeInterface $createdAt, string $ipAddress = '127.0.0.1'): PaymentResult
    {
        $payload = [
            'vnp_RequestId' => Str::random(32),
            'vnp_Version' => self::VERSION,
            'vnp_Command' => 'querydr',
            'vnp_TmnCode' => $this->tmnCode,
            'vnp_TxnRef' => $orderId,
            'vnp_TransactionDate' => $this->vnpDate($createdAt),
            'vnp_CreateDate' => $this->vnpDate(Date::now()),
            'vnp_IpAddr' => $this->ip($ipAddress),
            'vnp_OrderInfo' => "Truy van giao dich {$orderId}",
        ];

        $response = $this->send($payload, ['vnp_PromotionCode', 'vnp_PromotionAmount']);

        return $this->toResult($response, '00');
    }

    /**
     * Gửi yêu cầu hoàn tiền. Đừng tự động gọi lại khi lỗi mạng: hãy truy vấn trước để tránh hoàn hai lần.
     *
     * @param  DateTimeInterface  $createdAt  PaymentLink::$createdAt của giao dịch gốc.
     * @param  string  $createdBy  Người thực hiện hoàn tiền, để VNPay lưu vết.
     */
    public function refund(
        string $orderId,
        int $amount,
        DateTimeInterface $createdAt,
        string $createdBy,
        bool $partial = false,
        string $transactionId = '',
        string $ipAddress = '127.0.0.1',
    ): RefundResult {
        $payload = [
            'vnp_RequestId' => Str::random(32),
            'vnp_Version' => self::VERSION,
            'vnp_Command' => 'refund',
            'vnp_TmnCode' => $this->tmnCode,
            'vnp_TransactionType' => $partial ? '03' : '02',
            'vnp_TxnRef' => $orderId,
            'vnp_Amount' => (string) ($amount * 100),
            'vnp_TransactionNo' => $transactionId,
            'vnp_TransactionDate' => $this->vnpDate($createdAt),
            'vnp_CreateBy' => $this->plainText($createdBy),
            'vnp_CreateDate' => $this->vnpDate(Date::now()),
            'vnp_IpAddr' => $this->ip($ipAddress),
            'vnp_OrderInfo' => "Hoan tien giao dich {$orderId}",
        ];

        $response = $this->send($payload);

        return new RefundResult(
            gateway: 'vnpay',
            orderId: $orderId,
            amount: $amount,
            transactionId: $response['vnp_TransactionNo'] ?? '',
            message: $response['vnp_Message'] ?? '',
            raw: $response,
        );
    }

    /**
     * @param  array<string, string>  $payload  Thứ tự phần tử chính là thứ tự ký theo tài liệu VNPay.
     * @param  list<string>  $extraSignedFields
     * @return array<string, string>
     */
    private function send(array $payload, array $extraSignedFields = []): array
    {
        $payload['vnp_SecureHash'] = $this->signature->signPipe(array_values($payload));

        $json = $this->http->timeout((int) ($this->config['timeout'] ?? 30))
            ->acceptJson()
            ->post($this->config['api_url'], $payload)
            ->throw()
            ->json();

        $response = array_map(strval(...), array_filter(is_array($json) ? $json : [], is_scalar(...)));
        $code = $response['vnp_ResponseCode'] ?? '';

        if ($code !== '00') {
            throw new PaymentException("VNPay trả lỗi {$code}: ".($response['vnp_Message'] ?? 'không có mô tả'), $code, $response);
        }

        $signed = [
            'vnp_ResponseId', 'vnp_Command', 'vnp_ResponseCode', 'vnp_Message', 'vnp_TmnCode', 'vnp_TxnRef',
            'vnp_Amount', 'vnp_BankCode', 'vnp_PayDate', 'vnp_TransactionNo', 'vnp_TransactionType',
            'vnp_TransactionStatus', 'vnp_OrderInfo', ...$extraSignedFields,
        ];
        $expected = $this->signature->signPipe(array_map(fn ($field) => $response[$field] ?? '', $signed));

        if (! hash_equals($expected, strtolower($response['vnp_SecureHash'] ?? ''))) {
            throw new InvalidSignatureException('VNPay', ['Phản hồi của API truy vấn/hoàn tiền có chữ ký không khớp.']);
        }

        if (($response['vnp_TxnRef'] ?? '') !== $payload['vnp_TxnRef']) {
            throw new PaymentException('VNPay trả về giao dịch khác với giao dịch đã hỏi.', $code, $response);
        }

        return $response;
    }

    /** @param  array<string, mixed>  $params */
    private function toResult(array $params, string $responseCode): PaymentResult
    {
        $transactionStatus = $params['vnp_TransactionStatus'] ?? '';

        $status = match (true) {
            $responseCode === '00' && $transactionStatus === '00' => PaymentStatus::Paid,
            $responseCode === '07', in_array($transactionStatus, ['04', '07'], true) => PaymentStatus::NeedsReview,
            $transactionStatus === '01' => PaymentStatus::Pending,
            default => PaymentStatus::Failed,
        };

        return new PaymentResult(
            gateway: 'vnpay',
            orderId: $params['vnp_TxnRef'] ?? '',
            amount: intdiv((int) ($params['vnp_Amount'] ?? 0), 100),
            status: $status,
            transactionId: $params['vnp_TransactionNo'] ?? '',
            code: $responseCode === '00' ? $transactionStatus : $responseCode,
            message: $params['vnp_Message'] ?? '',
            raw: $params,
        );
    }

    /** @return array{string, string} */
    private function ipnReply(IpnOutcome $outcome): array
    {
        return match ($outcome) {
            IpnOutcome::Confirmed => ['00', 'Confirm Success'],
            IpnOutcome::AlreadyConfirmed => ['02', 'Order already confirmed'],
            IpnOutcome::OrderNotFound => ['01', 'Order not found'],
            IpnOutcome::InvalidAmount => ['04', 'Invalid amount'],
        };
    }

    /**
     * Đọc query string gốc: middleware TrimStrings và ConvertEmptyStringsToNull của Laravel
     * sửa $request->query(), làm chữ ký đúng thành sai.
     *
     * @return array<string, string>
     */
    private function rawQuery(Request $request): array
    {
        parse_str((string) $request->server->get('QUERY_STRING', ''), $params);

        return array_filter($params, is_string(...));
    }

    private function vnpDate(DateTimeInterface $date): string
    {
        return Date::instance($date)->setTimezone(new DateTimeZone(self::TIMEZONE))->format('YmdHis');
    }

    /** VNPay yêu cầu tiếng Việt không dấu, không ký tự đặc biệt, tối đa 255 ký tự. */
    private function plainText(string $text): string
    {
        $text = preg_replace('/[^A-Za-z0-9 .,:_-]+/', ' ', Str::ascii($text));

        return substr(Str::squish($text), 0, 255);
    }

    /** VNPay yêu cầu địa chỉ IP dài từ 7 ký tự, nên "::1" ở máy local không hợp lệ. */
    private function ip(string $ip): string
    {
        return strlen($ip) < 7 ? '127.0.0.1' : $ip;
    }
}
