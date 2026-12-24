<?php

return [

    'vnpay' => [
        'tmn_code' => env('VNPAY_TMN_CODE'),
        'hash_secret' => env('VNPAY_HASH_SECRET'),

        // Hai địa chỉ này khác host nhau trên production.
        // Mặc định là sandbox. VNPay cấp địa chỉ thật khi nghiệm thu xong.
        'payment_url' => env('VNPAY_PAYMENT_URL', 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html'),
        'api_url' => env('VNPAY_API_URL', 'https://sandbox.vnpayment.vn/merchant_webapi/api/transaction'),

        'return_url' => env('VNPAY_RETURN_URL'),
        'expire_minutes' => (int) env('VNPAY_EXPIRE_MINUTES', 15),
        'timeout' => (int) env('VNPAY_TIMEOUT', 30),
    ],

    'momo' => [
        'partner_code' => env('MOMO_PARTNER_CODE'),
        'access_key' => env('MOMO_ACCESS_KEY'),
        'secret_key' => env('MOMO_SECRET_KEY'),

        // Mặc định là sandbox. Production: https://payment.momo.vn
        'base_url' => env('MOMO_BASE_URL', 'https://test-payment.momo.vn'),

        'redirect_url' => env('MOMO_REDIRECT_URL'),
        'ipn_url' => env('MOMO_IPN_URL'),
        'request_type' => env('MOMO_REQUEST_TYPE', 'captureWallet'),

        // MoMo yêu cầu timeout tối thiểu 30 giây.
        'timeout' => (int) env('MOMO_TIMEOUT', 30),
    ],

];
