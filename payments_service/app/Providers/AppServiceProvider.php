<?php

namespace App\Providers;

use App\Infrastructure\DatabaseOutbox;
use App\Messaging\Outbox;
use App\Services\PaymentGateway;
use App\Services\SimulatedPaymentGateway;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Outbox::class, DatabaseOutbox::class);
        $this->app->bind(PaymentGateway::class, fn () => new SimulatedPaymentGateway(config('saga.success_rate')));
    }

    public function boot(): void
    {
        //
    }
}
