<?php

namespace Smithingdev\Vault;

use Illuminate\Support\ServiceProvider;

class VaultServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/vault.php', 'vault');

        $this->app->singleton(VaultService::class, function ($app): VaultService {
            return new VaultService($app['config']->get('vault', []));
        });

        $this->app->alias(VaultService::class, 'vault');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/vault.php' => $this->app->configPath('vault.php'),
            ], 'vault-config');
        }
    }
}
