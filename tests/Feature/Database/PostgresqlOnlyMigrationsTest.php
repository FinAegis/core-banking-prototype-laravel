<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

it('changes nothing on any other database', function (string $file) {
    if (DB::connection()->getDriverName() === 'pgsql') {
        $this->markTestSkipped('Checks that the migration is skipped on the other databases.');
    }

    $migration = require database_path("migrations/{$file}.php");

    expect(DB::pretend(fn () => $migration->up()))->toBe([])
        ->and(DB::pretend(fn () => $migration->down()))->toBe([]);
})->with([
    '2026_12_22_000001_add_postgresql_one_live_iap_subscription_index',
    '2026_12_22_000002_widen_asset_codes_on_postgresql',
]);
