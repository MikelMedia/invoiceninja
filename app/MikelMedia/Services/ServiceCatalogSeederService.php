<?php

namespace App\MikelMedia\Services;

use App\Factory\ProductFactory;
use App\Models\Company;
use App\Models\Product;

class ServiceCatalogSeederService
{
    /**
     * Seed Mikel Media's baseline service catalog into a company's Invoice Ninja products table.
     *
     * @return array{created:int, updated:int, skipped:int}
     */
    public function seedForCompany(Company $company, int $userId, bool $force = false): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0];
        $services = config('mikel_media.services', []);

        foreach ($services as $service) {
            $existing = Product::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('product_key', $service['product_key'])
                ->first();

            if ($existing) {
                if (!$force) {
                    $stats['skipped']++;
                    continue;
                }

                $existing->notes = $service['notes'];
                $existing->price = $service['price'];
                $existing->custom_value1 = $service['category'] ?? '';
                $existing->custom_value2 = $service['billing_cycle'] ?? 'one_time';
                $existing->custom_value3 = $service['name'] ?? $service['product_key'];
                $existing->custom_value4 = implode(', ', $service['keywords'] ?? []);
                $existing->save();
                $stats['updated']++;
                continue;
            }

            $product = ProductFactory::create($company->id, $userId);
            $product->product_key = $service['product_key'];
            $product->notes = $service['notes'];
            $product->price = $service['price'];
            $product->cost = 0;
            $product->quantity = 1;
            $product->custom_value1 = $service['category'] ?? '';
            $product->custom_value2 = $service['billing_cycle'] ?? 'one_time';
            $product->custom_value3 = $service['name'] ?? $service['product_key'];
            $product->custom_value4 = implode(', ', $service['keywords'] ?? []);
            $product->save();

            $stats['created']++;
        }

        return $stats;
    }
}
