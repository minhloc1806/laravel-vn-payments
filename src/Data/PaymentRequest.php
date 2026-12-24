<?php

namespace VnPayments\Data;

use InvalidArgumentException;

final readonly class PaymentRequest
{
    /**
     * @param  string  $orderId  Mã duy nhất cho mỗi lần thanh toán, không phải mỗi đơn hàng.
     * @param  int  $amount  Số tiền VND, ví dụ 150000. Package tự nhân 100 cho VNPay.
     * @param  array<string, string|int>  $extra  Tham số riêng của cổng, ví dụ ['vnp_BankCode' => 'VNPAYQR'].
     */
    public function __construct(
        public string $orderId,
        public int $amount,
        public string $description,
        public string $ipAddress = '127.0.0.1',
        public ?string $returnUrl = null,
        public array $extra = [],
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', $orderId) !== 1) {
            throw new InvalidArgumentException('orderId chỉ được gồm chữ không dấu, số, dấu chấm, gạch ngang, gạch dưới và dài tối đa 100 ký tự.');
        }

        if ($amount <= 0) {
            throw new InvalidArgumentException('amount phải lớn hơn 0.');
        }

        if (trim($description) === '') {
            throw new InvalidArgumentException('description không được để trống.');
        }
    }
}
