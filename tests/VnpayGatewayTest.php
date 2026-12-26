<?php

namespace VnPayments\Tests;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use VnPayments\Data\PaymentRequest;
use VnPayments\Data\PaymentResult;
use VnPayments\Enums\IpnOutcome;
use VnPayments\Enums\PaymentStatus;
use VnPayments\Exceptions\ConfigurationException;
use VnPayments\Exceptions\InvalidSignatureException;
use VnPayments\Exceptions\PaymentException;
use VnPayments\Vnpay\VnpayGateway;
use VnPayments\Vnpay\VnpaySignature;

class VnpayGatewayTest extends TestCase
{
    private const SECRET = 'test-secret';

    public function test_payment_url_matches_the_official_sample_algorithm(): void
    {
        Date::setTestNow('2026-12-24 18:30:00 UTC');

        $link = $this->gateway()->createPayment(new PaymentRequest('DH-1001', 150000, 'Thanh toán đơn hàng #1001', '::1'));

        [$base, $query] = explode('?', $link->url);
        parse_str($query, $params);

        $this->assertSame('https://sandbox.vnpayment.vn/paymentv2/vpcpay.html', $base);
        $this->assertSame('15000000', $params['vnp_Amount']);
        $this->assertSame('20261225013000', $params['vnp_CreateDate']);
        $this->assertSame('20261225014500', $params['vnp_ExpireDate']);
        $this->assertSame('Thanh toan don hang 1001', $params['vnp_OrderInfo']);
        $this->assertSame('127.0.0.1', $params['vnp_IpAddr']);
        $this->assertSame($this->officialHash($params), $params['vnp_SecureHash']);
        $this->assertSame('20261225013000', $link->createdAt->format('YmdHis'));
    }

    public function test_bank_code_is_signed_too(): void
    {
        $link = $this->gateway()->createPayment(new PaymentRequest('A1', 10000, 'Test', extra: ['vnp_BankCode' => 'VNPAYQR']));
        parse_str(parse_url($link->url, PHP_URL_QUERY), $params);

        $this->assertSame('VNPAYQR', $params['vnp_BankCode']);
        $this->assertSame($this->officialHash($params), $params['vnp_SecureHash']);
    }

    #[DataProvider('statuses')]
    public function test_it_maps_the_transaction_status(string $response, string $transaction, PaymentStatus $expected): void
    {
        $result = $this->gateway()->verify($this->signedCallback(['vnp_ResponseCode' => $response, 'vnp_TransactionStatus' => $transaction]));

        $this->assertSame($expected, $result->status);
        $this->assertSame(150000, $result->amount);
        $this->assertSame('DH-1001', $result->orderId);
    }

    public static function statuses(): array
    {
        return [
            'thành công' => ['00', '00', PaymentStatus::Paid],
            'khách hủy' => ['24', '02', PaymentStatus::Failed],
            'chỉ một mã thành công' => ['00', '02', PaymentStatus::Failed],
            'nghi ngờ gian lận' => ['07', '07', PaymentStatus::NeedsReview],
            'giao dịch đảo' => ['99', '04', PaymentStatus::NeedsReview],
            'chưa hoàn tất' => ['00', '01', PaymentStatus::Pending],
        ];
    }

    public function test_it_rejects_a_changed_amount(): void
    {
        $params = $this->signedCallback();
        $params['vnp_Amount'] = '100';

        $this->expectException(InvalidSignatureException::class);
        $this->gateway()->verify($params);
    }

    public function test_it_rejects_a_missing_or_malformed_signature(): void
    {
        foreach ([[], ['vnp_SecureHash' => ''], ['vnp_SecureHash' => ['x']]] as $params) {
            try {
                $this->gateway()->verify($params);
                $this->fail('Phải từ chối dữ liệu không có chữ ký.');
            } catch (InvalidSignatureException $e) {
                $this->assertSame(['Thiếu tham số vnp_SecureHash.'], $e->reasons);
            }
        }
    }

    /** Quan sát được trên sandbox ngày 26/12/2026: mỗi chiều VNPay để nguyên một nhóm ký tự khác nhau. */
    public function test_special_characters_are_encoded_the_way_vnpay_does(): void
    {
        $params = ['vnp_OrderInfo' => "Don (VIP)! *a* 'b' ~c"];

        $this->assertSame('vnp_OrderInfo=Don+%28VIP%29%21+*a*+%27b%27+%7Ec', VnpaySignature::canonical($params));
        $this->assertSame(
            'vnp_Command=pay&vnp_OrderInfo=Don+(VIP)!+*a*+%27b%27+%7Ec',
            VnpaySignature::canonical($params + ['vnp_Command' => 'pay']),
        );
        // Chuỗi "%21" do người dùng gõ không được biến thành "!".
        $this->assertSame('vnp_Command=pay&vnp_OrderInfo=%2521', VnpaySignature::canonical(['vnp_Command' => 'pay', 'vnp_OrderInfo' => '%21']));
    }

    public function test_ipn_survives_laravel_input_middleware(): void
    {
        $this->ipnRoute(fn () => IpnOutcome::Confirmed);

        $url = '/ipn?'.http_build_query($this->signedCallback(['vnp_OrderInfo' => ' co khoang trang ', 'vnp_BankTranNo' => '']));

        $this->get($url)->assertOk()->assertExactJson(['RspCode' => '00', 'Message' => 'Confirm Success']);
    }

    #[DataProvider('ipnOutcomes')]
    public function test_ipn_replies_with_the_code_vnpay_expects(IpnOutcome $outcome, string $code): void
    {
        $this->ipnRoute(fn (PaymentResult $result) => $outcome);

        $this->get('/ipn?'.http_build_query($this->signedCallback()))->assertOk()->assertJsonPath('RspCode', $code);
    }

    public static function ipnOutcomes(): array
    {
        return [
            [IpnOutcome::Confirmed, '00'],
            [IpnOutcome::AlreadyConfirmed, '02'],
            [IpnOutcome::OrderNotFound, '01'],
            [IpnOutcome::InvalidAmount, '04'],
        ];
    }

    public function test_ipn_does_not_call_the_app_when_the_signature_is_wrong(): void
    {
        $called = false;
        $this->ipnRoute(function () use (&$called) {
            $called = true;

            return IpnOutcome::Confirmed;
        });

        $response = $this->get('/ipn?'.http_build_query(['vnp_SecureHash' => str_repeat('a', 128)] + $this->signedCallback()));

        $response->assertOk()->assertExactJson(['RspCode' => '97', 'Message' => 'Invalid signature']);
        $this->assertFalse($called);
    }

    public function test_ipn_asks_vnpay_to_retry_when_the_app_fails(): void
    {
        $this->ipnRoute(fn () => throw new RuntimeException('Mất kết nối database'));

        $this->get('/ipn?'.http_build_query($this->signedCallback()))
            ->assertOk()
            ->assertExactJson(['RspCode' => '99', 'Message' => 'Unknown error']);
    }

    public function test_query_signs_in_the_documented_order_and_checks_the_reply(): void
    {
        Http::fake(fn () => Http::response($this->apiReply(['vnp_TransactionStatus' => '00'])));

        $result = $this->gateway()->query('DH-1001', Date::parse('2026-12-24 18:30:00 UTC'));

        $this->assertTrue($result->isPaid());
        $this->assertSame(150000, $result->amount);

        Http::assertSent(function (ClientRequest $request) {
            $fields = ['vnp_RequestId', 'vnp_Version', 'vnp_Command', 'vnp_TmnCode', 'vnp_TxnRef', 'vnp_TransactionDate', 'vnp_CreateDate', 'vnp_IpAddr', 'vnp_OrderInfo'];

            return $request->url() === 'https://sandbox.vnpayment.vn/merchant_webapi/api/transaction'
                && $request['vnp_TransactionDate'] === '20261225013000'
                && $request['vnp_SecureHash'] === $this->pipeHash($request->data(), $fields);
        });
    }

    public function test_refund_signs_in_the_documented_order(): void
    {
        Http::fake(fn () => Http::response($this->apiReply(['vnp_Command' => 'refund', 'vnp_TransactionStatus' => '05'], promotion: false)));

        $refund = $this->gateway()->refund('DH-1001', 50000, Date::parse('2026-12-24 18:30:00 UTC'), 'Trần Kế Toán', partial: true);

        $this->assertSame('14226112', $refund->transactionId);

        Http::assertSent(function (ClientRequest $request) {
            $fields = ['vnp_RequestId', 'vnp_Version', 'vnp_Command', 'vnp_TmnCode', 'vnp_TransactionType', 'vnp_TxnRef', 'vnp_Amount', 'vnp_TransactionNo', 'vnp_TransactionDate', 'vnp_CreateBy', 'vnp_CreateDate', 'vnp_IpAddr', 'vnp_OrderInfo'];

            return $request['vnp_TransactionType'] === '03'
                && $request['vnp_Amount'] === '5000000'
                && $request['vnp_CreateBy'] === 'Tran Ke Toan'
                && $request['vnp_SecureHash'] === $this->pipeHash($request->data(), $fields);
        });
    }

    public function test_api_errors_keep_the_vnpay_code(): void
    {
        Http::fake(fn () => Http::response(['vnp_ResponseCode' => '91', 'vnp_Message' => 'Transaction not found']));

        try {
            $this->gateway()->query('DH-1001', Date::now());
            $this->fail('Phải báo lỗi.');
        } catch (PaymentException $e) {
            $this->assertSame('91', $e->gatewayCode);
            $this->assertStringContainsString('Transaction not found', $e->getMessage());
        }
    }

    public function test_it_rejects_a_forged_api_reply(): void
    {
        Http::fake(fn () => Http::response(['vnp_Amount' => '1'] + $this->apiReply()));

        $this->expectException(InvalidSignatureException::class);
        $this->gateway()->query('DH-1001', Date::now());
    }

    public function test_it_rejects_a_reply_about_another_order(): void
    {
        Http::fake(fn () => Http::response($this->apiReply(['vnp_TxnRef' => 'DH-9999'])));

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('giao dịch khác');
        $this->gateway()->query('DH-1001', Date::now());
    }

    #[DataProvider('badSecrets')]
    public function test_it_explains_a_bad_configuration(?string $secret, string $message): void
    {
        config(['vn-payments.vnpay.hash_secret' => $secret]);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($message);
        $this->gateway();
    }

    public static function badSecrets(): array
    {
        return [[null, 'config:clear'], ['', 'config:clear'], ["test-secret\n", 'khoảng trắng']];
    }

    private function gateway(): VnpayGateway
    {
        return $this->app->make(VnpayGateway::class);
    }

    private function ipnRoute(callable $handler): void
    {
        Route::get('/ipn', fn (Request $request, VnpayGateway $vnpay) => $vnpay->handleIpn($request, $handler))
            ->middleware(self::LARAVEL_INPUT_MIDDLEWARE);
    }

    private function signedCallback(array $override = []): array
    {
        $params = $override + [
            'vnp_Amount' => '15000000',
            'vnp_BankCode' => 'NCB',
            'vnp_OrderInfo' => 'Thanh toan don hang: 1001',
            'vnp_PayDate' => '20261225013500',
            'vnp_ResponseCode' => '00',
            'vnp_TmnCode' => 'TESTCODE',
            'vnp_TransactionNo' => '14226112',
            'vnp_TransactionStatus' => '00',
            'vnp_TxnRef' => 'DH-1001',
        ];

        return $params + ['vnp_SecureHash' => $this->officialHash($params)];
    }

    private function apiReply(array $override = [], bool $promotion = true): array
    {
        $reply = $override + [
            'vnp_ResponseId' => 'abc123', 'vnp_Command' => 'querydr', 'vnp_ResponseCode' => '00', 'vnp_Message' => 'Success',
            'vnp_TmnCode' => 'TESTCODE', 'vnp_TxnRef' => 'DH-1001', 'vnp_Amount' => '15000000', 'vnp_BankCode' => 'NCB',
            'vnp_PayDate' => '20261225013500', 'vnp_TransactionNo' => '14226112', 'vnp_TransactionType' => '01',
            'vnp_TransactionStatus' => '00', 'vnp_OrderInfo' => 'Truy van',
        ];
        $fields = ['vnp_ResponseId', 'vnp_Command', 'vnp_ResponseCode', 'vnp_Message', 'vnp_TmnCode', 'vnp_TxnRef', 'vnp_Amount', 'vnp_BankCode', 'vnp_PayDate', 'vnp_TransactionNo', 'vnp_TransactionType', 'vnp_TransactionStatus', 'vnp_OrderInfo'];

        if ($promotion) {
            array_push($fields, 'vnp_PromotionCode', 'vnp_PromotionAmount');
        }

        return $reply + ['vnp_SecureHash' => $this->pipeHash($reply, $fields)];
    }

    /** Chép lại vòng lặp trong code mẫu PHP của VNPay, cố ý không dùng code của package. */
    private function officialHash(array $inputData): string
    {
        unset($inputData['vnp_SecureHash']);
        ksort($inputData);
        $i = 0;
        $hashData = '';
        foreach ($inputData as $key => $value) {
            if ($i == 1) {
                $hashData = $hashData.'&'.urlencode($key).'='.urlencode($value);
            } else {
                $hashData = $hashData.urlencode($key).'='.urlencode($value);
                $i = 1;
            }
        }

        return hash_hmac('sha512', $hashData, self::SECRET);
    }

    private function pipeHash(array $data, array $fields): string
    {
        return hash_hmac('sha512', implode('|', array_map(fn ($f) => $data[$f] ?? '', $fields)), self::SECRET);
    }
}
