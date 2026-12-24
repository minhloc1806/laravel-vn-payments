<?php

namespace VnPayments\Exceptions;

class InvalidSignatureException extends PaymentException
{
    /** @param  list<string>  $reasons  Nguyên nhân có thể. Chỉ ghi log, không hiện cho khách. */
    public function __construct(string $gateway, public readonly array $reasons)
    {
        parent::__construct("Chữ ký {$gateway} không hợp lệ. ".implode(' ', $reasons));
    }
}
