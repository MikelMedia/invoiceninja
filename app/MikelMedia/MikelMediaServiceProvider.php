<?php

namespace App\MikelMedia;

use App\Events\Payment\PaymentWasCreated;
use App\MikelMedia\Console\Commands\CheckRetainersCommand;
use App\MikelMedia\Console\Commands\SeedServicesCommand;
use App\MikelMedia\Console\Commands\SyncPaymentPlansCommand;
use App\MikelMedia\Services\ClientOnboardingService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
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

        Event::listen(PaymentWasCreated::class, function (PaymentWasCreated $event): void {
            try {
                app(ClientOnboardingService::class)->handlePaymentCreated($event->payment);
            } catch (\Throwable $e) {
                Log::warning('[MikelMedia PaymentWasCreated] Onboarding/CRM listener failed cleanly', [
                    'payment_id' => $event->payment->id ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                SeedServicesCommand::class,
                SyncPaymentPlansCommand::class,
                CheckRetainersCommand::class,
            ]);
        }
    }
}
