<?php

namespace Central\Bridge;

use Illuminate\Support\ServiceProvider;

class BridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/central-bridge.php', 'central-bridge');

        $this->app->singleton(CentralClient::class, fn () => new CentralClient(
            (string) config('central-bridge.central_url'),
            (string) config('central-bridge.token'),
            (string) config('central-bridge.product'),
            (int) config('central-bridge.timeout', 30),
        ));
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/central-bridge.php' => config_path('central-bridge.php'),
        ], 'central-bridge-config');
    }
}
