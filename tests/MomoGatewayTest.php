<?php

namespace VnPayments\Tests;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use VnPayments\Data\PaymentRequest;
use VnPayments\Enums\IpnOutcome;
use VnPayments\Enums\PaymentStatus;
use VnPayments\Exceptions\InvalidSignatureException;
use VnPayments\Exceptions\PaymentException;
use VnPayments\Momo\MomoGateway;

class MomoGatewayTest extends TestCase
{
    public function test_create_signs_like_the_official_sample(): void
    {
        Http::fake(['test-payment.momo.vn/*' => Http::response(['resultCode' => 0, 'payUrl' => 'https://test-payment.momo.vn/pay/abc'])]);

        $link = $this->gateway()->createPayment(new PaymentRequest('DH-1001', 150000, 'Thanh toán đơn #1001'));

        $this->assertSame('https://test-payment.momo.vn/pay/abc', $link->url);

        Http::assertSent(function (ClientRequest $r) {
            $raw = 'accessKey=test-access&amount='.$r['amount'].'&extraData='.$r['extraData'].'&ipnUrl='.$r['ipnUrl'].'&orderId='.$r['orderId']
                .'&orderInfo='.$r['orderInfo'].'&partnerCode='.$r['partnerCode'].'&redirectUrl='.$r['redirectUrl'].'&requestId='.$r['requestId'].'&requestType='.$r['requestType'];

            return $r->url() === 'https://test-payment.momo.vn/v2/gateway/api/create'
                && $r['amount'] === 150000
                && $r['orderInfo'] === 'Thanh toán đơn #1001'
                && $r['signature'] === $this->hmac($raw);
        });
    }

    public function test_create_reports_the_momo_error_even_on_http_400(): void
    {
        Http::fake(fn () => Http::response(['resultCode' => 41, 'message' => 'Trùng orderId'], 400));

        try {
            $this->gateway()->createPayment(new PaymentRequest('DH-1001', 150000, 'Test'));
            $this->fail('Phải báo lỗi.');
        } catch (PaymentException $e) {
            $this->assertSame('41', $e->gatewayCode);
            $this->assertStringContainsString('Trùng orderId', $e->getMessage());
        }
    }

    public function test_an_unreadable_server_error_is_not_swallowed(): void
    {
        Http::fake(fn () => Http::response('<html>Bad gateway</html>', 502));

        $this->expectException(RequestException::class);
        $this->gateway()->query('DH-1001');
    }

    public function test_ipn_survives_laravel_input_middleware(): void
    {
        $this->ipnRoute(fn () => IpnOutcome::Confirmed);

        // extraData rỗng bị ConvertEmptyStringsToNull đổi thành null, orderInfo bị TrimStrings cắt khoảng trắng.
        $this->postJson('/ipn', $this->signedCallback(['extraData' => '', 'orderInfo' => ' Đơn 1001 ']))->assertNoContent();
    }

    #[DataProvider('ipnOutcomes')]
    public function test_ipn_status_codes(IpnOutcome $outcome, int $status): void
    {
        $this->ipnRoute(fn () => $outcome);

        $this->postJson('/ipn', $this->signedCallback())->assertStatus($status);
    }

    public static function ipnOutcomes(): array
    {
        return [
            [IpnOutcome::Confirmed, 204],
            [IpnOutcome::AlreadyConfirmed, 204],
            [IpnOutcome::OrderNotFound, 404],
            [IpnOutcome::InvalidAmount, 422],
        ];
    }

    public function test_ipn_rejects_bad_signatures_and_reports_app_errors(): void
    {
        $this->ipnRoute(fn () => throw new RuntimeException('Mất kết nối database'));

        $this->postJson('/ipn', ['amount' => 1] + $this->signedCallback())->assertStatus(400);
        $this->postJson('/ipn', [])->assertStatus(400);
        $this->postJson('/ipn', $this->signedCallback())->assertStatus(500);
    }

    public function test_the_redirect_page_can_be_verified(): void
    {
        $request = Request::create('/return?'.http_build_query($this->signedCallback()));

        $this->assertTrue($this->gateway()->verify($request)->isPaid());
    }

    /** URL thật của một giao dịch thành công trên sandbox ngày 26/12/2026, cùng bộ khóa test công khai. */
    public function test_it_accepts_a_real_paid_redirect(): void
    {
        $this->useSandboxKeys();

        $result = $this->gateway()->verify(Request::create('/momo?partnerCode=MOMO&orderId=TEST-20261226044042-361&requestId=9de54996-9251-4ff4-bfe7-8ce468064132&amount=10000&orderInfo=Thu+IPN+sandbox&orderType=momo_wallet&transId=4940497686&resultCode=0&message=Successful.&payType=napas&responseTime=1798260645276&extraData=&signature=7701d4299954cf5e480f39439865c31906fba081f5ba9dbe3bfbfc01bc0dcef4'));

        $this->assertTrue($result->isPaid());
        $this->assertSame(10000, $result->amount);
        $this->assertSame('4940497686', $result->transactionId);
    }

    /** URL thật do sandbox MoMo ký ngày 24/12/2026, với bộ khóa test công khai trong nodejs/MoMo.js của họ. */
    public function test_it_accepts_a_real_sandbox_redirect(): void
    {
        $this->useSandboxKeys();

        $result = $this->gateway()->verify(Request::create('/momo?partnerCode=MOMO&orderId=TEST-20261224133005-177&requestId=6a73ac98-ab4c-4688-9230-2aa7ef1d236e&amount=10000&orderInfo=Th%E1%BB%AD+sandbox%3A+%C4%91%C6%A1n+h%C3%A0ng+s%E1%BB%91+1&orderType=momo_wallet&transId=1798119030771&resultCode=1006&message=Giao+d%E1%BB%8Bch+b%E1%BB%8B+t%E1%BB%AB+ch%E1%BB%91i+b%E1%BB%9Fi+ng%C6%B0%E1%BB%9Di+d%C3%B9ng.&payType=&responseTime=1798119030776&extraData=&signature=6d16bdc7f0666a54eb84b4ae9a8f1599bad42ce1b04804c44011922a59f73163'));

        $this->assertSame(PaymentStatus::Failed, $result->status);
        $this->assertSame('1006', $result->code);
        $this->assertSame(10000, $result->amount);
    }

    private function useSandboxKeys(): void
    {
        config(['vn-payments.momo' => [
            'partner_code' => 'MOMO',
            'access_key' => 'F8BBA842ECF85',
            'secret_key' => 'K951B6PE1waDMi640xX08PD3vg6EkVlz',
        ]]);
    }

    #[DataProvider('statuses')]
    public function test_it_maps_result_codes(int $code, PaymentStatus $expected): void
    {
        $result = $this->gateway()->verify($this->signedCallback(['resultCode' => $code]));

        $this->assertSame($expected, $result->status);
        $this->assertSame(150000, $result->amount);
        $this->assertSame('2820086739', $result->transactionId);
    }

    public static function statuses(): array
    {
        return [[0, PaymentStatus::Paid], [1006, PaymentStatus::Failed], [7000, PaymentStatus::Pending], [99, PaymentStatus::NeedsReview]];
    }

    public function test_it_lists_missing_fields(): void
    {
        try {
            $this->gateway()->verify(['signature' => 'abc', 'orderId' => 'DH-1001']);
            $this->fail('Phải từ chối.');
        } catch (InvalidSignatureException $e) {
            $this->assertStringContainsString('extraData', $e->reasons[0]);
        }
    }

    public function test_query_signs_like_the_official_sample(): void
    {
        Http::fake(fn () => Http::response(['orderId' => 'DH-1001', 'amount' => 150000, 'transId' => 2820086739, 'resultCode' => 0]));

        $this->assertTrue($this->gateway()->query('DH-1001')->isPaid());

        Http::assertSent(fn (ClientRequest $r) => $r['signature'] === $this->hmac(
            'accessKey=test-access&orderId=DH-1001&partnerCode=MOMOTEST&requestId='.$r['requestId']
        ));
    }

    public function test_an_api_error_is_not_reported_as_a_failed_payment(): void
    {
        Http::fake(fn () => Http::response(['orderId' => 'DH-1001', 'resultCode' => 42, 'message' => 'Không tìm thấy']));

        $this->expectException(PaymentException::class);
        $this->gateway()->query('DH-1001');
    }

    public function test_a_wrong_key_is_not_reported_as_a_failed_payment(): void
    {
        // Phản hồi thật của sandbox khi secret_key sai: HTTP 400, không có orderId.
        Http::fake(fn () => Http::response(['requestId' => 'x', 'resultCode' => 11007, 'message' => 'Invalid signature. Check raw signature before signed.'], 400));

        try {
            $this->gateway()->query('DH-1001');
            $this->fail('Phải báo lỗi.');
        } catch (PaymentException $e) {
            $this->assertSame('11007', $e->gatewayCode);
            $this->assertStringContainsString('secret_key', $e->getMessage());
        }
    }

    public function test_refund_signs_like_the_official_sample(): void
    {
        Http::fake(fn () => Http::response(['resultCode' => 0, 'transId' => 99, 'message' => 'Thành công']));

        $this->assertSame('99', $this->gateway()->refund('HT-1', 50000, '2820086739', 'Hoàn tiền')->transactionId);

        Http::assertSent(fn (ClientRequest $r) => $r['transId'] === 2820086739 && $r['signature'] === $this->hmac(
            'accessKey=test-access&amount=50000&description=Hoàn tiền&orderId=HT-1&partnerCode=MOMOTEST&requestId='.$r['requestId'].'&transId=2820086739'
        ));
    }

    private function gateway(): MomoGateway
    {
        return $this->app->make(MomoGateway::class);
    }

    private function ipnRoute(callable $handler): void
    {
        Route::post('/ipn', fn (Request $request, MomoGateway $momo) => $momo->handleIpn($request, $handler))
            ->middleware(self::LARAVEL_INPUT_MIDDLEWARE);
    }

    private function signedCallback(array $override = []): array
    {
        $p = $override + [
            'partnerCode' => 'MOMOTEST', 'orderId' => 'DH-1001', 'requestId' => 'req-1', 'amount' => 150000,
            'orderInfo' => 'Thanh toán đơn 1001', 'orderType' => 'momo_wallet', 'transId' => 2820086739, 'resultCode' => 0,
            'message' => 'Thành công.', 'payType' => 'qr', 'responseTime' => 1766600000000, 'extraData' => '',
        ];

        // Chuỗi ký trong ipn_momo.php của MoMo.
        $raw = 'accessKey=test-access&amount='.$p['amount'].'&extraData='.$p['extraData'].'&message='.$p['message'].'&orderId='.$p['orderId']
            .'&orderInfo='.$p['orderInfo'].'&orderType='.$p['orderType'].'&partnerCode='.$p['partnerCode'].'&payType='.$p['payType']
            .'&requestId='.$p['requestId'].'&responseTime='.$p['responseTime'].'&resultCode='.$p['resultCode'].'&transId='.$p['transId'];

        return $p + ['signature' => $this->hmac($raw)];
    }

    private function hmac(string $data): string
    {
        return hash_hmac('sha256', $data, 'test-secret');
    }
}
