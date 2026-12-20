<?php

namespace App\MikelMedia;

use App\Events\Payment\PaymentWasCreated;
use App\MikelMedia\Console\Commands\CheckRetainersCommand;
use App\MikelMedia\Console\Commands\SeedServicesCommand;
use App\MikelMedia\Console\Commands\SyncPaymentPlansCommand;
use App\MikelMedia\Services\TelegramNotifierService;
use Illuminate\Support\Facades\Event;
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
            $notifier = app(TelegramNotifierService::class);
            if (!$notifier->isConfigured()) {
                return;
            }
            $payment = $event->payment;
            $clientName = TelegramNotifierService::esc((string) ($payment->client?->name ?: 'Cliente'));
            $amount = number_format((float) $payment->amount, 2);
            $invNums = $payment->invoices()->pluck('number')->filter()->implode(', ');
            $invLine = $invNums !== '' ? "\n<b>Factura:</b> <code>" . TelegramNotifierService::esc($invNums) . "</code>" : '';
            $ref = trim((string) ($payment->transaction_reference ?? ''));
            $refLine = $ref !== '' ? "\n<b>Ref:</b> <code>" . TelegramNotifierService::esc($ref) . "</code>" : '';

            $notifier->send(
                "💰 <b>¡PAGO RECIBIDO!</b>\n<b>Cliente:</b> {$clientName}\n<b>Monto:</b> \${$amount} USD{$invLine}{$refLine}",
                [['text' => '💳 Ver en Invoice Ninja', 'url' => url('/payments')]]
            );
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
