<?php

namespace VnPayments\Data;

use VnPayments\Enums\PaymentStatus;

final readonly class PaymentResult
{
    /**
     * @param  int  $amount  Số tiền VND, đã chia 100 với VNPay.
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $gateway,
        public string $orderId,
        public int $amount,
        public PaymentStatus $status,
        public string $transactionId,
        public string $code,
        public string $message = '',
        public array $raw = [],
    ) {}

    public function isPaid(): bool
    {
        return $this->status === PaymentStatus::Paid;
    }
}
