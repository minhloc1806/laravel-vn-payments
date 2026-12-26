<?php

namespace VnPayments\Momo;

use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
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

/** MoMo AIO v2. */
final readonly class MomoGateway
{
    private const CREATE_FIELDS = ['amount', 'extraData', 'ipnUrl', 'orderId', 'orderInfo', 'partnerCode', 'redirectUrl', 'requestId', 'requestType'];

    private const CALLBACK_FIELDS = ['amount', 'extraData', 'message', 'orderId', 'orderInfo', 'orderType', 'partnerCode', 'payType', 'requestId', 'responseTime', 'resultCode', 'transId'];

    private const QUERY_FIELDS = ['orderId', 'partnerCode', 'requestId'];

    private const REFUND_FIELDS = ['amount', 'description', 'orderId', 'partnerCode', 'requestId', 'transId'];

    private string $partnerCode;

    private string $accessKey;

    private string $secretKey;

    /** @param  array<string, mixed>  $config */
    public function __construct(#[SensitiveParameter] private array $config, private Http $http)
    {
        $this->partnerCode = ConfigurationException::check('momo.partner_code', $config['partner_code'] ?? null);
        $this->accessKey = ConfigurationException::check('momo.access_key', $config['access_key'] ?? null);
        $this->secretKey = ConfigurationException::check('momo.secret_key', $config['secret_key'] ?? null);
    }

    public function createPayment(PaymentRequest $payment): PaymentLink
    {
        $response = $this->send('create', [
            'orderId' => $payment->orderId,
            'amount' => $payment->amount,
            'orderInfo' => $payment->description,
            'redirectUrl' => $payment->returnUrl
                ?? ConfigurationException::check('momo.redirect_url', $this->config['redirect_url'] ?? null),
            'ipnUrl' => ConfigurationException::check('momo.ipn_url', $this->config['ipn_url'] ?? null),
            'requestType' => $this->config['request_type'] ?? 'captureWallet',
            'extraData' => '',
            'autoCapture' => true,
            ...$payment->extra,
        ], self::CREATE_FIELDS);

        $this->ensureSuccessful($response);

        if (! is_string($response['payUrl'] ?? null) || $response['payUrl'] === '') {
            throw new PaymentException('MoMo không trả về payUrl.', '0', $response);
        }

        return new PaymentLink($response['payUrl'], $payment->orderId, Date::now()->toDateTimeImmutable(), $response);
    }

    /**
     * Kiểm tra dữ liệu MoMo gửi về, dùng cho cả IPN (POST JSON) và trang redirect (GET).
     *
     * @param  Request|array<string, mixed>  $input
     *
     * @throws InvalidSignatureException
     */
    public function verify(Request|array $input): PaymentResult
    {
        $params = $input instanceof Request ? $this->rawInput($input) : $input;
        $given = $params['signature'] ?? null;

        if (! is_string($given) || ! hash_equals($this->sign($params, self::CALLBACK_FIELDS), strtolower($given))) {
            throw new InvalidSignatureException('MoMo', $this->explain($params));
        }

        return $this->toResult($params);
    }

    /**
     * Xử lý trọn một lần gọi IPN. Trả 204 khi đã ghi nhận, mã lỗi HTTP khi chưa.
     *
     * @param  callable(PaymentResult): IpnOutcome  $handler  Có thể bị gọi nhiều lần cho cùng một giao dịch.
     */
    public function handleIpn(Request $request, callable $handler): Response
    {
        try {
            $status = $this->ipnStatus($handler($this->verify($request)));
        } catch (InvalidSignatureException $e) {
            logger()->warning($e->getMessage());
            $status = 400;
        } catch (Throwable $e) {
            report($e);
            $status = 500;
        }

        return new Response('', $status);
    }

    /** Hỏi MoMo kết quả giao dịch, dùng khi IPN không tới. */
    public function query(string $orderId): PaymentResult
    {
        $response = $this->send('query', ['orderId' => $orderId], self::QUERY_FIELDS);
        $code = (int) ($response['resultCode'] ?? 99);

        // Mã dưới 1000 cũng là lỗi gọi API, dù HTTP là 200.
        if ($code !== 0 && $code < 1000) {
            $this->ensureSuccessful($response);
        }

        if (($response['orderId'] ?? '') !== $orderId) {
            throw new PaymentException('MoMo trả về giao dịch khác với giao dịch đã hỏi.', (string) $code, $response);
        }

        return $this->toResult($response);
    }

    /**
     * Gửi yêu cầu hoàn tiền. Khi lỗi mạng, đừng tạo mã mới: gọi query($refundId) để biết kết quả,
     * nếu MoMo chưa có mã đó (1005) thì gọi lại với cùng $refundId.
     *
     * Lỗi 41 nghĩa là MoMo đã nhận $refundId này từ trước. Lần hoàn đã bị từ chối thì phải dùng mã mới.
     *
     * @param  string  $refundId  Mã duy nhất cho lần hoàn này, khác orderId của giao dịch gốc.
     * @param  string  $transactionId  PaymentResult::$transactionId của giao dịch gốc.
     */
    public function refund(string $refundId, int $amount, string $transactionId, string $description = ''): RefundResult
    {
        $response = $this->send('refund', [
            'orderId' => $refundId,
            'amount' => $amount,
            'transId' => (int) $transactionId,
            'description' => $description,
        ], self::REFUND_FIELDS);

        $this->ensureSuccessful($response);

        return new RefundResult(
            gateway: 'momo',
            orderId: $refundId,
            amount: $amount,
            transactionId: (string) ($response['transId'] ?? ''),
            message: (string) ($response['message'] ?? ''),
            raw: $response,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>  $fields
     */
    private function sign(array $params, array $fields): string
    {
        $data = 'accessKey='.$this->accessKey;

        foreach ($fields as $field) {
            $value = $params[$field] ?? '';
            $data .= "&{$field}=".(is_scalar($value) ? $value : '');
        }

        return hash_hmac('sha256', $data, $this->secretKey);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $signedFields
     * @return array<string, mixed>
     */
    private function send(string $action, array $payload, array $signedFields): array
    {
        $payload = ['partnerCode' => $this->partnerCode, 'requestId' => (string) Str::uuid(), 'lang' => 'vi', ...$payload];
        $payload['signature'] = $this->sign($payload, $signedFields);

        $response = $this->http->timeout((int) ($this->config['timeout'] ?? 30))
            ->acceptJson()
            ->post(rtrim($this->config['base_url'], '/')."/v2/gateway/api/{$action}", $payload);

        $json = $response->json();

        // MoMo kèm resultCode cả khi trả HTTP 4xx, nên ưu tiên thông báo đó.
        if (! is_array($json) || ! isset($json['resultCode'])) {
            $response->throw();

            throw new PaymentException('MoMo trả về dữ liệu không đọc được.');
        }

        // HTTP 4xx/5xx là lỗi gọi API (ví dụ 11007 sai chữ ký), không nói gì về trạng thái giao dịch.
        if ($response->failed()) {
            $this->ensureSuccessful($json);
        }

        return $json;
    }

    /** @param  array<string, mixed>  $response */
    private function ensureSuccessful(array $response): void
    {
        $code = (string) $response['resultCode'];

        if ($code !== '0') {
            $hint = $code === '11007' ? ' Kiểm tra access_key, secret_key và partner_code có cùng một bộ không.' : '';

            throw new PaymentException("MoMo trả lỗi {$code}: ".($response['message'] ?? 'không có mô tả').$hint, $code, $response);
        }
    }

    /** @param  array<string, mixed>  $params */
    private function toResult(array $params): PaymentResult
    {
        $code = (int) ($params['resultCode'] ?? 99);

        $status = match (true) {
            $code === 0 => PaymentStatus::Paid,
            in_array($code, [1000, 7000, 7002, 9000], true) => PaymentStatus::Pending,
            $code >= 1000 => PaymentStatus::Failed,
            default => PaymentStatus::NeedsReview,
        };

        return new PaymentResult(
            gateway: 'momo',
            orderId: (string) ($params['orderId'] ?? ''),
            amount: (int) ($params['amount'] ?? 0),
            status: $status,
            transactionId: (string) ($params['transId'] ?? ''),
            code: (string) $code,
            message: (string) ($params['message'] ?? ''),
            raw: $params,
        );
    }

    private function ipnStatus(IpnOutcome $outcome): int
    {
        return match ($outcome) {
            IpnOutcome::Confirmed, IpnOutcome::AlreadyConfirmed => 204,
            IpnOutcome::OrderNotFound => 404,
            IpnOutcome::InvalidAmount => 422,
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<string>
     */
    private function explain(array $params): array
    {
        if (($params['signature'] ?? '') === '') {
            return ['Thiếu tham số signature.'];
        }

        $reasons = [];
        $missing = array_diff(self::CALLBACK_FIELDS, array_keys($params));

        if ($missing !== []) {
            $reasons[] = 'Thiếu trường: '.implode(', ', $missing).'.';
        }

        if (isset($params['partnerCode']) && $params['partnerCode'] !== $this->partnerCode) {
            $reasons[] = 'partnerCode không trùng với cấu hình.';
        }

        return $reasons ?: ['Khả năng cao là access_key hoặc secret_key sai (lẫn sandbox với production) hoặc dữ liệu đã bị thay đổi.'];
    }

    /**
     * Đọc dữ liệu gốc, vì middleware của Laravel cắt khoảng trắng và đổi chuỗi rỗng thành null.
     *
     * @return array<string, mixed>
     */
    private function rawInput(Request $request): array
    {
        if ($request->isMethod('GET')) {
            parse_str((string) $request->server->get('QUERY_STRING', ''), $params);

            return $params;
        }

        $params = json_decode($request->getContent(), true);

        return is_array($params) ? $params : [];
    }
}
