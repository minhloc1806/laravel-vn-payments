<?php

namespace VnPayments\Tests;

use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase as Orchestra;
use VnPayments\VnPaymentsServiceProvider;

abstract class TestCase extends Orchestra
{
    protected const LARAVEL_INPUT_MIDDLEWARE = [TrimStrings::class, ConvertEmptyStringsToNull::class];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    protected function getPackageProviders($app): array
    {
        return [VnPaymentsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('vn-payments.vnpay.tmn_code', 'TESTCODE');
        $app['config']->set('vn-payments.vnpay.hash_secret', 'test-secret');
        $app['config']->set('vn-payments.vnpay.return_url', 'https://shop.test/vnpay/return');

        $app['config']->set('vn-payments.momo.partner_code', 'MOMOTEST');
        $app['config']->set('vn-payments.momo.access_key', 'test-access');
        $app['config']->set('vn-payments.momo.secret_key', 'test-secret');
        $app['config']->set('vn-payments.momo.redirect_url', 'https://shop.test/momo/return');
        $app['config']->set('vn-payments.momo.ipn_url', 'https://shop.test/momo/ipn');
    }
}
