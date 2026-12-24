<?php

namespace VnPayments\Exceptions;

use RuntimeException;

class PaymentException extends RuntimeException
{
    /** @param  array<string, mixed>  $raw */
    public function __construct(string $message, public readonly string $gatewayCode = '', public readonly array $raw = [])
    {
        parent::__construct($message);
    }
}
