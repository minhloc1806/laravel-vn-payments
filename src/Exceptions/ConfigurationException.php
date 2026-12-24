<?php

namespace VnPayments\Exceptions;

class ConfigurationException extends PaymentException
{
    public static function check(string $key, mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            throw new self("Thiếu cấu hình vn-payments.{$key}. Kiểm tra .env rồi chạy: php artisan config:clear");
        }

        if (trim($value) !== $value) {
            throw new self("Cấu hình vn-payments.{$key} có khoảng trắng hoặc xuống dòng thừa ở đầu hoặc cuối.");
        }

        return $value;
    }
}
