<?php

namespace App\Providers;

use App\Http\Middleware\CabinetMiddleware;
use App\Queue\MerchantDatabaseConnector;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->app['queue']->addConnector('merchant-database', fn () => new MerchantDatabaseConnector($this->app['db']));

        Livewire::addPersistentMiddleware([
            CabinetMiddleware::class,
            \App\Http\Middleware\CabinetAdmin::class,
        ]);
    }
}
