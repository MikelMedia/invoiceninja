<?php

namespace App\MikelMedia\Console\Commands;

use App\MikelMedia\Services\RetainerMonitorService;
use App\Models\Company;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CheckRetainersCommand extends Command
{
    protected $signature = 'mikel:check-retainers';
    protected $description = 'Evaluate client Evergreen Retainer credit balances against configured thresholds';

    public function handle(RetainerMonitorService $monitor): int
    {
        $flagged = 0;
        foreach (Company::withoutGlobalScopes()->get() as $company) {
            foreach ($monitor->getClientRetainerStatus($company->id) as $row) {
                if ($row['needs_replenishment']) {
                    $flagged++;
                    Log::info('[MikelMedia Evergreen Retainer] Replenishment recommended', $row);
                    $this->warn("Client {$row['client_name']}: credit \${$row['credit_balance']} < min \${$row['min_balance']} (top-up \${$row['recommended_top_up']})");
                }
            }
        }

        $this->info("Retainer check complete. {$flagged} client(s) flagged for replenishment.");
        return self::SUCCESS;
    }
}
