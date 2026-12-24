<?php

/**
 * Gọi thử sandbox thật của VNPay và MoMo bằng khóa trong file .env.
 *
 *   php examples/sandbox.php momo
 *   php examples/sandbox.php vnpay
 *
 * Truy vấn lại một giao dịch sau khi đã trả tiền thử:
 *
 *   php examples/sandbox.php momo <orderId>
 *   php examples/sandbox.php vnpay <orderId> <createdAt>
 */

use Dotenv\Dotenv;
use Illuminate\Http\Client\Factory as Http;
use VnPayments\Data\PaymentRequest;
use VnPayments\Exceptions\PaymentException;
use VnPayments\Momo\MomoGateway;
use VnPayments\Vnpay\VnpayGateway;

require __DIR__.'/../vendor/autoload.php';

Dotenv::createImmutable(dirname(__DIR__))->safeLoad();

$config = require __DIR__.'/../config/vn-payments.php';
[$name, $orderId, $createdAt] = [$argv[1] ?? '', $argv[2] ?? null, $argv[3] ?? null];

// Chỉ cho phép sandbox, để không vô tình tạo giao dịch thật.
$urls = $config['momo']['base_url'].' '.$config['vnpay']['payment_url'].' '.$config['vnpay']['api_url'];
if (substr_count($urls, 'https://sandbox.vnpayment.vn/') !== 2 || ! str_starts_with($urls, 'https://test-payment.momo.vn')) {
    exit("Dừng lại: .env đang trỏ ra ngoài sandbox.\n");
}

$config['vnpay']['return_url'] = $config['vnpay']['return_url'] ?: 'https://example.com/vnpay/return';
$config['momo']['redirect_url'] = $config['momo']['redirect_url'] ?: 'https://example.com/momo/return';
$config['momo']['ipn_url'] = $config['momo']['ipn_url'] ?: 'https://example.com/momo/ipn';

$http = new Http;

try {
    $gateway = match ($name) {
        'momo' => new MomoGateway($config['momo'], $http),
        'vnpay' => new VnpayGateway($config['vnpay'], $http),
        default => exit("Cách dùng: php examples/sandbox.php momo|vnpay [orderId] [createdAt]\n"),
    };

    if ($orderId === null) {
        $link = $gateway->createPayment(new PaymentRequest('TEST-'.date('YmdHis').'-'.random_int(100, 999), 10000, 'Thử sandbox: đơn hàng số 1'));
        $orderId = $link->orderId;
        $createdAt = $link->createdAt->format(DATE_ATOM);

        echo "Tạo link: OK\n  orderId:   {$orderId}\n  createdAt: {$createdAt}\n  url:       {$link->url}\n";

        if ($name === 'vnpay') {
            // VNPay chỉ kiểm chữ ký khi mở URL. Nếu từ chối, họ chuyển sang trang Error kèm mã lỗi.
            $page = $http->timeout(30)->get($link->url);
            $final = (string) $page->effectiveUri();
            $rejected = $page->failed() || str_contains($final, 'Error');
            echo 'Mở trang thanh toán: '.($rejected ? 'BỊ TỪ CHỐI' : 'OK')." (HTTP {$page->status()}, ".strtok($final, '?').")\n";

            if (preg_match('/[?&]code=(\w+)/', $final, $m)) {
                echo "  mã lỗi: {$m[1]}\n";
            }
        }
    }

    $result = $name === 'vnpay'
        ? $gateway->query($orderId, new DateTimeImmutable($createdAt ?? 'now'))
        : $gateway->query($orderId);

    echo "Truy vấn: OK\n  trạng thái: {$result->status->value}\n  mã:         {$result->code}\n  số tiền:    {$result->amount}\n  mô tả:      {$result->message}\n";
} catch (PaymentException $e) {
    echo "LỖI [{$e->gatewayCode}]: {$e->getMessage()}\n";
    exit(1);
}
