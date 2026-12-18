<?php

namespace App\MikelMedia\Services;

use App\MikelMedia\Models\RetainerAlert;
use App\Models\Client;
use App\Models\Credit;

class RetainerMonitorService
{
    /**
     * Return client credit (retainer) balances and Evergreen replenishment status for a company.
     */
    public function getClientRetainerStatus(int $companyId): array
    {
        $defaultMin = (float) config('mikel_media.retainers.default_min_balance', 250);
        $alerts = RetainerAlert::where('company_id', $companyId)->get()->keyBy('client_id');

        $clients = Client::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_deleted', false)
            ->orderBy('name')
            ->get();

        $results = [];

        foreach ($clients as $client) {
            $creditBalance = (float) Credit::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('client_id', $client->id)
                ->where('is_deleted', false)
                ->sum('balance');

            $alert = $alerts->get($client->id);
            $minBalance = $alert ? (float) $alert->min_balance : $defaultMin;
            $needsReplenishment = $alert && $alert->is_active && $creditBalance < $minBalance;

            $results[] = [
                'client_id' => $client->id,
                'client_name' => $client->present()->name(),
                'credit_balance' => round($creditBalance, 2),
                'min_balance' => round($minBalance, 2),
                'evergreen_enabled' => (bool) ($alert?->is_active ?? false),
                'needs_replenishment' => $needsReplenishment,
                'recommended_top_up' => $needsReplenishment ? round(max(0, $minBalance - $creditBalance), 2) : 0.0,
            ];
        }

        return $results;
    }

    public function upsertAlert(int $companyId, int $clientId, float $minBalance, bool $isActive = true): RetainerAlert
    {
        return RetainerAlert::updateOrCreate(
            ['company_id' => $companyId, 'client_id' => $clientId],
            ['min_balance' => round($minBalance, 2), 'is_active' => $isActive]
        );
    }
}
