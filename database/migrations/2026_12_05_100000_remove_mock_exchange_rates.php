<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * Production only: delete the exchange rates the demo mock provider wrote.
 *
 * Until v7.19.25 the mock was the only rate provider registered in
 * production. Rows it wrote carry source "registry" (stored through the rate
 * service) or "Mock Exchange Rate Provider" (stored by the provider refresh
 * endpoint). Rows an operator entered keep their own source and stay. The
 * owner approved the deletion on 2026-12-04. Other environments are left alone.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (! app()->environment('production')) {
            return;
        }

        $pairs = DB::table('exchange_rates')
            ->whereIn('source', ['registry', 'Mock Exchange Rate Provider'])
            ->distinct()
            ->get(['from_asset_code', 'to_asset_code']);

        DB::table('exchange_rates')
            ->whereIn('source', ['registry', 'Mock Exchange Rate Provider'])
            ->delete();

        // ExchangeRateService caches each pair's row for 15 minutes.
        foreach ($pairs as $pair) {
            Cache::forget("exchange_rate:{$pair->from_asset_code}:{$pair->to_asset_code}");
        }
    }

    public function down(): void
    {
        // Deleted made-up rates are not restored.
    }
};
