<?php

namespace App\MikelMedia\Console\Commands;

use App\MikelMedia\Services\ServiceCatalogSeederService;
use App\Models\Company;
use Illuminate\Console\Command;

class SeedServicesCommand extends Command
{
    protected $signature = 'mikel:seed-services {--force : Overwrite existing Mikel Media product notes and prices}';
    protected $description = 'Seed Mikel Media baseline services and pricing into Invoice Ninja products';

    public function handle(ServiceCatalogSeederService $seeder): int
    {
        $companies = Company::withoutGlobalScopes()->get();
        if ($companies->isEmpty()) {
            $this->warn('No companies found yet. Complete /setup first, then run php artisan mikel:seed-services.');
            return self::SUCCESS;
        }

        foreach ($companies as $company) {
            $userId = (int) ($company->owner()?->id ?? 1);
            $stats = $seeder->seedForCompany($company, $userId, (bool) $this->option('force'));
            $this->info("Company #{$company->id} ({$company->present()->name()}): {$stats['created']} created, {$stats['updated']} updated, {$stats['skipped']} skipped.");
        }

        return self::SUCCESS;
    }
}
