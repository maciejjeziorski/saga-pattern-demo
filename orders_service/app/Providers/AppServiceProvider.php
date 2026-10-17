<?php

namespace App\Providers;

use App\Infrastructure\DatabaseOutbox;
use App\Messaging\Outbox;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Outbox::class, DatabaseOutbox::class);
    }

    public function boot(): void
    {
        //
    }
}
