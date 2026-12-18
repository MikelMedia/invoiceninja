<?php

namespace App\MikelMedia\Console\Commands;

use App\MikelMedia\Services\PaymentPlanService;
use Illuminate\Console\Command;

class SyncPaymentPlansCommand extends Command
{
    protected $signature = 'mikel:sync-plans';
    protected $description = 'Reconcile active Mikel Media payment plan installments against paid invoices and overdue dates';

    public function handle(PaymentPlanService $service): int
    {
        $result = $service->syncAllActivePlans();
        $this->info(sprintf(
            'Checked %d plans: %d installments reconciled, %d marked overdue.',
            $result['plans_checked'],
            $result['installments_reconciled'],
            $result['overdue_marked']
        ));

        return self::SUCCESS;
    }
}
