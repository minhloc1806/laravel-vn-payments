<?php

namespace VnPayments;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\ServiceProvider;
use VnPayments\Console\DiagnoseVnpayCommand;
use VnPayments\Momo\MomoGateway;
use VnPayments\Vnpay\VnpayGateway;

class VnPaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/vn-payments.php', 'vn-payments');

        $this->app->bind(VnpayGateway::class, fn (Application $app) => new VnpayGateway(
            $app['config']['vn-payments.vnpay'], $app->make(Http::class),
        ));

        $this->app->bind(MomoGateway::class, fn (Application $app) => new MomoGateway(
            $app['config']['vn-payments.momo'], $app->make(Http::class),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/vn-payments.php' => config_path('vn-payments.php')], 'vn-payments-config');
            $this->commands([DiagnoseVnpayCommand::class]);
        }
    }
}
