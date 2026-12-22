<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** The definition of a named check constraint, or an empty string when it does not exist. */
function pgCheckDefinition(string $table, string $constraint): string
{
    return (string) DB::scalar(
        'SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = ?::regclass AND conname = ?',
        [$table, $constraint],
    );
}

beforeEach(function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Checks the PostgreSQL branch of the migrations.');
    }
});

it('lets an asset be a basket', function () {
    expect(pgCheckDefinition('assets', 'assets_type_check'))
        ->toContain("'basket'")
        ->toContain("'fiat'")
        ->toContain("'custom'");
});

it('has the performance indexes', function () {
    expect(Schema::hasIndex('account_balances', 'idx_account_asset_balance'))->toBeTrue()
        ->and(Schema::hasIndex('accounts', 'idx_account_frozen_status'))->toBeTrue();
});

it('accepts the identity check statuses on CGO investments', function () {
    $definition = pgCheckDefinition('cgo_investments', 'cgo_investments_status_check');

    foreach (['pending', 'confirmed', 'cancelled', 'refunded', 'kyc_required', 'aml_review', 'payment_failed', 'expired'] as $status) {
        expect($definition)->toContain("'{$status}'");
    }
});

it('lets a user have no identity check level', function () {
    $column = collect(Schema::getColumns('users'))->firstWhere('name', 'kyc_level');

    expect(pgCheckDefinition('users', 'users_kyc_level_check'))->toContain("'none'")
        ->and($column['nullable'] ?? null)->toBeTrue();
});

it('allows one live store subscription per user', function () {
    $user = User::factory()->create();
    $insert = fn (string $status) => DB::table('iap_subscriptions')->insert([
        'id'      => (string) Str::uuid(),
        'user_id' => $user->id,
        'store'   => 'apple',
        'tier'    => 'pro',
        'status'  => $status,
    ]);

    $insert('active');
    $insert('expired');

    foreach (['active', 'trialing', 'past_due', 'grace_period', 'paused'] as $live) {
        expect(fn () => DB::transaction(fn () => $insert($live)))->toThrow(UniqueConstraintViolationException::class);
    }

    expect(DB::table('iap_subscriptions')->where('user_id', $user->id)->count())->toBe(2);
});

it('keeps asset codes 50 characters long and required, with their delete rules', function (string $table, string $column, ?string $deleteRule) {
    $definition = collect(Schema::getColumns($table))->firstWhere('name', $column);

    expect($definition['type'] ?? null)->toBe('character varying(50)')
        ->and($definition['nullable'] ?? null)->toBeFalse();

    if ($deleteRule !== null) {
        $key = collect(Schema::getForeignKeys($table))->first(fn (array $key): bool => $key['columns'] === [$column]);

        expect($key['on_delete'] ?? null)->toBe($deleteRule);
    }
})->with([
    ['assets', 'code', null],
    ['basket_assets', 'code', null],
    ['account_balances', 'asset_code', 'no action'],
    ['basket_components', 'asset_code', 'no action'],
    ['basket_performances', 'basket_asset_code', 'cascade'],
    ['basket_values', 'basket_asset_code', 'cascade'],
    ['component_performances', 'asset_code', 'no action'],
    ['custodian_transfers', 'asset_code', 'no action'],
    ['exchange_rates', 'from_asset_code', 'no action'],
    ['exchange_rates', 'to_asset_code', 'no action'],
    ['settlements', 'asset_code', 'no action'],
]);
