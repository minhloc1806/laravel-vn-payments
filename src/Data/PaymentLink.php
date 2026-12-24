<?php

namespace VnPayments\Data;

use DateTimeImmutable;

final readonly class PaymentLink
{
    /**
     * @param  DateTimeImmutable  $createdAt  Hãy lưu lại: VNPay bắt gửi đúng thời điểm này khi truy vấn và hoàn tiền.
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $url,
        public string $orderId,
        public DateTimeImmutable $createdAt,
        public array $raw = [],
    ) {}
}
