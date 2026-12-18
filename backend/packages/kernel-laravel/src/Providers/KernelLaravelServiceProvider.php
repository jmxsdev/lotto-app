<?php

namespace Lotto\KernelLaravel\Providers;

use Illuminate\Support\ServiceProvider;
use Lotto\KernelLaravel\Console\ProvisionSuperMasterCommand;
use Lotto\KernelLaravel\Console\ProvisionSystemAdminCommand;

final class KernelLaravelServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Los puertos del kernel se enlazan aquí cuando existan los adaptadores.
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

        $this->publishes([
            __DIR__.'/../../database/migrations' => database_path('migrations'),
        ], 'kernel-migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([
                ProvisionSuperMasterCommand::class,
                ProvisionSystemAdminCommand::class,
            ]);
        }
    }
}
