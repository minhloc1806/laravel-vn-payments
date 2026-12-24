<?php

namespace VnPayments\Console;

use Illuminate\Console\Command;
use VnPayments\Exceptions\InvalidSignatureException;
use VnPayments\Vnpay\VnpayGateway;

class DiagnoseVnpayCommand extends Command
{
    protected $signature = 'vnpay:diagnose {url : URL thanh toán hoặc URL VNPay gọi về, đặt trong dấu nháy}';

    protected $description = 'Giải thích vì sao chữ ký trong một URL VNPay bị sai';

    public function handle(VnpayGateway $vnpay): int
    {
        $url = (string) $this->argument('url');
        parse_str(parse_url($url, PHP_URL_QUERY) ?: $url, $params);

        try {
            $vnpay->verify($params);
        } catch (InvalidSignatureException $e) {
            $this->components->error('Chữ ký không hợp lệ.');
            $this->components->bulletList($e->reasons);

            return self::FAILURE;
        }

        $this->components->info('Chữ ký hợp lệ.');

        return self::SUCCESS;
    }
}
