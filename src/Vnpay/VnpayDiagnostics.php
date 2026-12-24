<?php

namespace VnPayments\Vnpay;

use SensitiveParameter;

/**
 * Tìm lý do chữ ký VNPay sai bằng cách thử lại những lỗi thường gặp.
 * Chỉ để giải thích: không bao giờ dùng kết quả ở đây để chấp nhận một giao dịch.
 */
final readonly class VnpayDiagnostics
{
    public function __construct(
        private string $tmnCode,
        #[SensitiveParameter] private string $secret,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @return list<string>
     */
    public function explain(array $params): array
    {
        $params = array_filter($params, is_string(...));
        $given = strtolower($params['vnp_SecureHash'] ?? '');

        if ($given === '') {
            return ['Thiếu tham số vnp_SecureHash.'];
        }

        $reasons = [];
        $tmnCode = $params['vnp_TmnCode'] ?? '';

        if ($tmnCode !== '' && $tmnCode !== $this->tmnCode) {
            $reasons[] = "vnp_TmnCode là {$tmnCode} nhưng cấu hình đang là {$this->tmnCode}. Mỗi TmnCode có HashSecret riêng.";
        }

        $match = $this->findMistake($params, $given);

        if ($match !== null) {
            $reasons[] = $match;
        } elseif (strlen($given) !== 128) {
            $reasons[] = 'vnp_SecureHash dài '.strlen($given).' ký tự. HMAC-SHA512 luôn dài 128, nên chữ ký bị cắt hoặc dùng thuật toán khác.';
        } elseif ($reasons === []) {
            $reasons[] = 'Không khớp lỗi thường gặp nào. Khả năng cao là HashSecret sai (lẫn sandbox với production) hoặc dữ liệu đã bị thay đổi trên đường đi.';
        }

        return $reasons;
    }

    /** @param  array<string, string>  $params */
    private function findMistake(array $params, string $given): ?string
    {
        $unsigned = array_filter(array_diff_key($params, ['vnp_SecureHash' => 1, 'vnp_SecureHashType' => 1]), fn ($v) => $v !== '');
        $vnp = array_filter($unsigned, fn ($key) => str_starts_with($key, 'vnp_'), ARRAY_FILTER_USE_KEY);
        $sorted = $vnp;
        ksort($sorted, SORT_STRING);
        $canonical = VnpaySignature::canonical($params);

        $wrongData = [
            'Dữ liệu được ký khi chưa URL-encode giá trị. Hãy dùng urlencode() cho cả tên và giá trị.' => $this->join($sorted, fn ($v) => $v),
            'Dữ liệu được ký bằng rawurlencode() (khoảng trắng thành %20). VNPay dùng urlencode() (khoảng trắng thành +).' => $this->join($sorted, rawurlencode(...)),
            'Tham số chưa được sắp xếp theo tên trước khi ký. Hãy gọi ksort().' => $this->join($vnp, urlencode(...)),
            'vnp_SecureHashType bị đưa vào dữ liệu ký. Hãy bỏ nó ra cùng với vnp_SecureHash.' => $this->join($this->sorted($vnp + array_intersect_key($params, ['vnp_SecureHashType' => 1])), urlencode(...)),
            'Tham số không bắt đầu bằng vnp_ bị đưa vào dữ liệu ký.' => $this->join($this->sorted($unsigned), urlencode(...)),
            'Tham số rỗng bị đưa vào dữ liệu ký, trong khi VNPay bỏ qua nó. Hãy bỏ tham số rỗng trước khi ký.' => VnpaySignature::canonical($params, keepEmpty: true),
        ];

        if (ctype_digit($sorted['vnp_Amount'] ?? '')) {
            $wrongData['vnp_Amount đã bị chia 100 trước khi kiểm tra chữ ký. Hãy kiểm tra chữ ký trước, chia sau.']
                = $this->join(['vnp_Amount' => $sorted['vnp_Amount'].'00'] + $sorted, urlencode(...), sort: true);
        }

        foreach ($wrongData as $reason => $data) {
            if ($data !== $canonical && hash_equals(hash_hmac('sha512', $data, $this->secret), $given)) {
                return $reason;
            }
        }

        $wrongAlgorithms = [
            'HMAC-SHA256' => hash_hmac('sha256', $canonical, $this->secret),
            'SHA512 thường' => hash('sha512', $this->secret.$canonical),
            'SHA256 thường' => hash('sha256', $this->secret.$canonical),
            'MD5' => md5($this->secret.$canonical),
        ];

        foreach ($wrongAlgorithms as $name => $hash) {
            if (hash_equals($hash, $given)) {
                return "Chữ ký dùng {$name}. Phiên bản 2.1.0 cần HMAC-SHA512.";
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $params
     * @return array<string, string>
     */
    private function sorted(array $params): array
    {
        ksort($params, SORT_STRING);

        return $params;
    }

    /**
     * @param  array<string, string>  $params
     * @param  callable(string): string  $encode
     */
    private function join(array $params, callable $encode, bool $sort = false): string
    {
        $pairs = [];

        foreach ($sort ? $this->sorted($params) : $params as $key => $value) {
            $pairs[] = $encode((string) $key).'='.$encode($value);
        }

        return implode('&', $pairs);
    }
}
