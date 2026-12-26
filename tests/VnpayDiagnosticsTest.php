<?php

namespace VnPayments\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use VnPayments\Exceptions\InvalidSignatureException;
use VnPayments\Vnpay\VnpayGateway;
use VnPayments\Vnpay\VnpaySignature;

class VnpayDiagnosticsTest extends TestCase
{
    private const SECRET = 'test-secret';

    // Thứ tự cố ý không theo bảng chữ cái, để phát hiện được lỗi quên sắp xếp.
    private const PARAMS = [
        'vnp_TxnRef' => 'DH-1001',
        'vnp_TmnCode' => 'TESTCODE',
        'vnp_OrderInfo' => 'Thanh toan: 1001',
        'vnp_Amount' => '15000000',
    ];

    /** @param  callable(array<string, string>): array<string, string>  $mistake */
    #[DataProvider('mistakes')]
    public function test_it_names_the_mistake(callable $mistake, string $expected): void
    {
        $reasons = $this->reasons($mistake(self::PARAMS));

        $this->assertCount(1, $reasons);
        $this->assertStringContainsString($expected, $reasons[0]);
        $this->assertStringNotContainsString(self::SECRET, $reasons[0]);
    }

    public static function mistakes(): array
    {
        $hmac = fn (string $data, string $algo = 'sha512') => hash_hmac($algo, $data, self::SECRET);
        $join = fn (array $p, callable $encode) => implode('&', array_map(fn ($k, $v) => $k.'='.$encode($v), array_keys($p), $p));
        $sort = function (array $p) {
            ksort($p);

            return $p;
        };
        $canonical = VnpaySignature::canonical(...);

        return [
            'không encode' => [fn ($p) => $p + ['vnp_SecureHash' => $hmac($join($sort($p), fn ($v) => $v))], 'chưa URL-encode'],
            'rawurlencode' => [fn ($p) => $p + ['vnp_SecureHash' => $hmac($join($sort($p), 'rawurlencode'))], 'rawurlencode()'],
            'không sắp xếp' => [fn ($p) => $p + ['vnp_SecureHash' => $hmac($join($p, 'urlencode'))], 'ksort()'],
            'ký cả SecureHashType' => [function ($p) use ($hmac, $join, $sort) {
                $p['vnp_SecureHashType'] = 'HMACSHA512';

                return $p + ['vnp_SecureHash' => $hmac($join($sort($p), 'urlencode'))];
            }, 'vnp_SecureHashType'],
            'ký cả tham số lạ' => [function ($p) use ($hmac, $join, $sort) {
                $p['utm_source'] = 'zalo';

                return $p + ['vnp_SecureHash' => $hmac($join($sort($p), 'urlencode'))];
            }, 'không bắt đầu bằng vnp_'],
            // Sandbox VNPay trả lỗi 70 cho URL này (thử ngày 24/12/2026).
            'ký cả tham số rỗng' => [function ($p) use ($hmac, $join, $sort) {
                $p += ['vnp_Command' => 'pay', 'vnp_BankCode' => ''];

                return $p + ['vnp_SecureHash' => $hmac($join($sort($p), 'urlencode'))];
            }, 'Tham số rỗng'],
            // Ba kiểu mã hóa dưới đây đều bị sandbox VNPay trả lỗi 70 (thử ngày 26/12/2026).
            'mã hóa dấu ngoặc' => [function ($p) use ($hmac, $join, $sort) {
                $p = ['vnp_Command' => 'pay', 'vnp_OrderInfo' => 'Don (VIP)'] + $p;

                return $p + ['vnp_SecureHash' => $hmac($join($sort($p), 'urlencode'))];
            }, '! ( ) *'],
            'encodeURIComponent' => [function ($p) use ($hmac, $join, $sort) {
                $p = ['vnp_Command' => 'pay', 'vnp_OrderInfo' => "Don 'VIP'"] + $p;

                return $p + ['vnp_SecureHash' => $hmac($join($sort($p), fn ($v) => str_replace('%27', "'", urlencode($v))))];
            }, 'encodeURIComponent()'],
            'hex chữ thường' => [fn ($p) => $p + ['vnp_SecureHash' => $hmac(str_replace('%3A', '%3a', $canonical($p)))], 'chữ hoa'],
            'chia 100 trước' => [fn ($p) => ['vnp_Amount' => '150000'] + $p + ['vnp_SecureHash' => $hmac($canonical($p))], 'chia 100'],
            'SHA256' => [fn ($p) => $p + ['vnp_SecureHash' => $hmac($canonical($p), 'sha256')], 'HMAC-SHA256'],
            'MD5' => [fn ($p) => $p + ['vnp_SecureHash' => md5(self::SECRET.$canonical($p))], 'MD5'],
            'bị cắt' => [fn ($p) => $p + ['vnp_SecureHash' => substr($hmac($canonical($p)), 0, 100)], '100 ký tự'],
            'sai secret' => [fn ($p) => $p + ['vnp_SecureHash' => hash_hmac('sha512', $canonical($p), 'other')], 'HashSecret sai'],
            'sai TmnCode' => [fn ($p) => ['vnp_TmnCode' => 'PRODCODE'] + $p + ['vnp_SecureHash' => str_repeat('a', 128)], 'PRODCODE'],
        ];
    }

    public function test_an_unsigned_empty_param_is_fine(): void
    {
        // Sandbox VNPay chấp nhận URL này (thử ngày 24/12/2026).
        $signature = hash_hmac('sha512', VnpaySignature::canonical(self::PARAMS), self::SECRET);
        $result = $this->app->make(VnpayGateway::class)->verify(self::PARAMS + ['vnp_BankCode' => '', 'vnp_SecureHash' => $signature]);

        $this->assertSame('DH-1001', $result->orderId);
    }

    public function test_the_command_explains_a_url(): void
    {
        $signature = hash_hmac('sha256', VnpaySignature::canonical(self::PARAMS), self::SECRET);
        $url = 'https://shop.test/return?'.http_build_query(self::PARAMS + ['vnp_SecureHash' => $signature]);

        $this->artisan('vnpay:diagnose', ['url' => $url])->expectsOutputToContain('HMAC-SHA256')->assertFailed();
    }

    public function test_the_command_accepts_a_valid_url(): void
    {
        $signature = (new VnpaySignature(self::SECRET))->sign(self::PARAMS);
        $url = 'https://shop.test/return?'.http_build_query(self::PARAMS + ['vnp_SecureHash' => $signature]);

        $this->artisan('vnpay:diagnose', ['url' => $url])->expectsOutputToContain('hợp lệ')->assertSuccessful();
    }

    /** @return list<string> */
    private function reasons(array $params): array
    {
        try {
            $this->app->make(VnpayGateway::class)->verify($params);
        } catch (InvalidSignatureException $e) {
            return $e->reasons;
        }

        $this->fail('Chữ ký sai mà vẫn được chấp nhận.');
    }
}
