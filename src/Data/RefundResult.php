<?php

namespace VnPayments\Data;

/** Cổng đã nhận yêu cầu hoàn tiền. Tiền có thể chưa về tài khoản khách ngay. */
final readonly class RefundResult
{
    /** @param  array<string, mixed>  $raw */
    public function __construct(
        public string $gateway,
        public string $orderId,
        public int $amount,
        public string $transactionId,
        public string $message = '',
        public array $raw = [],
    ) {}
}
