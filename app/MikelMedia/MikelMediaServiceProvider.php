<?php

namespace App\MikelMedia;

use App\MikelMedia\Console\Commands\CheckRetainersCommand;
use App\MikelMedia\Console\Commands\SeedServicesCommand;
use App\MikelMedia\Console\Commands\SyncPaymentPlansCommand;
use Illuminate\Support\ServiceProvider;

class MikelMediaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(config_path('mikel_media.php'), 'mikel_media');
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/mikel_media.php'));

        if ($this->app->runningInConsole()) {
            $this->commands([
                SeedServicesCommand::class,
                SyncPaymentPlansCommand::class,
                CheckRetainersCommand::class,
            ]);
        }
    }
}
