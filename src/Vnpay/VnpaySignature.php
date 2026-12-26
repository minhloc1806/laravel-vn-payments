<?php

namespace VnPayments\Vnpay;

use SensitiveParameter;

final readonly class VnpaySignature
{
    // VNPay không mã hóa giống urlencode() của PHP, và mỗi chiều một kiểu (thử trên sandbox ngày 26/12/2026).
    private const REQUEST_UNESCAPED = ['%21' => '!', '%28' => '(', '%29' => ')', '%2A' => '*'];

    private const CALLBACK_UNESCAPED = ['%2A' => '*'];

    public function __construct(#[SensitiveParameter] private string $secret) {}

    /** @param  array<string, mixed>  $params */
    public function sign(array $params): string
    {
        return $this->hash(self::canonical($params));
    }

    /** @param  array<string, mixed>  $params */
    public function matches(array $params): bool
    {
        $given = $params['vnp_SecureHash'] ?? null;

        if (! is_string($given) || $given === '') {
            return false;
        }

        $given = strtolower($given);

        if (hash_equals($this->sign($params), $given)) {
            return true;
        }

        // vnp_Command chỉ có trong URL gửi đi, nơi VNPay chắc chắn bỏ qua tham số rỗng.
        // Với dữ liệu VNPay gửi về, code mẫu của họ lại ký cả tham số rỗng, nên chấp nhận cả hai.
        return ! isset($params['vnp_Command'])
            && hash_equals($this->hash(self::canonical($params, keepEmpty: true)), $given);
    }

    /**
     * API truy vấn và hoàn tiền ký trên chuỗi nối bằng "|", khác với URL thanh toán.
     *
     * @param  list<string>  $values
     */
    public function signPipe(array $values): string
    {
        return $this->hash(implode('|', $values));
    }

    /**
     * Chuỗi dữ liệu để ký: chỉ lấy vnp_*, bỏ chữ ký và tham số rỗng, xếp theo tên, URL-encode (khoảng trắng thành "+").
     * URL gửi đi (có vnp_Command) để nguyên ! ( ) *, còn dữ liệu VNPay gửi về chỉ để nguyên *.
     *
     * @param  array<string, mixed>  $params
     */
    public static function canonical(array $params, bool $keepEmpty = false): string
    {
        $params = array_filter($params, fn ($key) => str_starts_with((string) $key, 'vnp_'), ARRAY_FILTER_USE_KEY);
        unset($params['vnp_SecureHash'], $params['vnp_SecureHashType']);

        if (! $keepEmpty) {
            $params = array_filter($params, fn ($value) => $value !== '');
        }

        ksort($params, SORT_STRING);

        return strtr(
            http_build_query($params, '', '&', PHP_QUERY_RFC1738),
            isset($params['vnp_Command']) ? self::REQUEST_UNESCAPED : self::CALLBACK_UNESCAPED,
        );
    }

    private function hash(string $data): string
    {
        return hash_hmac('sha512', $data, $this->secret);
    }
}
