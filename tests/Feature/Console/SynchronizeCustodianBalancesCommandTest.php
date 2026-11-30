<?php

declare(strict_types=1);

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Asset\Models\Asset;
use App\Domain\Custodian\Contracts\ICustodianConnector;
use App\Domain\Custodian\Models\CustodianAccount;
use App\Domain\Custodian\Services\BalanceSynchronizationService;
use App\Domain\Custodian\Services\CustodianRegistry;
use App\Domain\Custodian\ValueObjects\AccountInfo;
use Illuminate\Support\Str;
use Tests\Support\LedgerBalances;

/*
 * Regression for the production failure:
 *   SQLSTATE[42S22] Unknown column 'sync_status' in 'WHERE'
 *
 * BalanceSynchronizationService writes sync_status / sync_error and the stats
 * query filters on sync_status, but no migration ever created those columns.
 *
 * NOTE: the exact "unknown column" error only reproduces on MySQL. SQLite
 * silently rewrites the unknown double-quoted identifier as a string literal
 * (`WHERE 'sync_status' = 'failed'`), so it never raised. The MySQL-faithful
 * reproduction lives in tests/MultiConnection/Custodian. This fast-suite test
 * still guards the regression: if the column/migration disappears, the write is
 * dropped and the count below collapses to 0.
 */
it('counts custodian accounts that failed to sync in the last hour', function () {
    $account = Account::factory()->create();

    CustodianAccount::factory()->create([
        'account_uuid'   => $account->uuid,
        'status'         => 'active',
        'sync_status'    => 'failed',
        'sync_error'     => 'Custodian not available',
        'last_synced_at' => now()->subMinutes(10),
    ]);

    $stats = app(BalanceSynchronizationService::class)->getSynchronizationStats();

    expect($stats['total_accounts'])->toBe(1);
    expect($stats['failed_last_hour'])->toBe(1);
});

/*
 * The per-account sync path read $custodianAccount->custodian_id and
 * ->external_account_id — neither is a real column (they are custodian_name and
 * custodian_account_id), so getConnector() received null and threw a TypeError
 * the moment any active account existed. It also looked the account up with
 * Account::findOrFail($account_uuid), but account_uuid maps to accounts.uuid,
 * not the bigint PK, so the lookup threw ModelNotFoundException. This asserts
 * the connector is asked with the real column values and the sync succeeds.
 */
it('syncs active accounts through the scheduled path using the real column values', function () {
    $account = Account::factory()->create();

    $custodian = CustodianAccount::factory()->create([
        'account_uuid'         => $account->uuid,
        'custodian_name'       => 'mock',
        'custodian_account_id' => 'ext-acct-123',
        'status'               => 'active',
        'last_synced_at'       => null,
    ]);

    $connector = Mockery::mock(ICustodianConnector::class);
    $connector->shouldReceive('isAvailable')->andReturnTrue();
    // Proves external_account_id -> custodian_account_id: the connector is asked
    // for the stored external id, not null.
    $connector->shouldReceive('getAccountInfo')->once()->with('ext-acct-123')
        ->andReturn(new AccountInfo(
            accountId: 'ext-acct-123',
            name: 'Mock Account',
            status: 'active',
            balances: [],
        ));

    $registry = Mockery::mock(CustodianRegistry::class);
    // Proves custodian_id -> custodian_name: getConnector receives 'mock'.
    $registry->shouldReceive('getConnector')->once()->with('mock')->andReturn($connector);

    $service = new BalanceSynchronizationService($registry, app(LedgerPostingService::class));

    // synchronizeAllBalances() is the scheduled (no-arg) entry point that was
    // failing in production. Before the column fixes it would TypeError on
    // getConnector(null) the moment an active account existed.
    $results = $service->synchronizeAllBalances();

    expect($results['synchronized'])->toBe(1);
    expect($results['failed'])->toBe(0);
    expect($custodian->fresh()->sync_status)->toBe('success');
});

/*
 * `custodian:sync-balances --custodian=X` (without --force) called
 * $query->needsSynchronization(), a scope that did not exist — every such
 * invocation threw BadMethodCallException. This asserts the scope exists and
 * returns only never-synced or stale (>5 min) accounts.
 */
it('needsSynchronization scope returns never-synced and stale accounts only', function () {
    $make = function ($lastSyncedAt) {
        $account = Account::factory()->create();

        return CustodianAccount::factory()->create([
            'account_uuid'   => $account->uuid,
            'status'         => 'active',
            'last_synced_at' => $lastSyncedAt,
        ]);
    };

    $never = $make(null);
    $stale = $make(now()->subMinutes(10));
    $fresh = $make(now()->subMinute());

    $ids = CustodianAccount::needsSynchronization()->pluck('id')->all();

    expect($ids)->toContain($never->id);
    expect($ids)->toContain($stale->id);
    expect($ids)->not->toContain($fresh->id);
});

/*
 * A custodian sync brings the account to the custodian's figure through
 * LedgerPostingService: the stream, the row and a history row move together,
 * the difference is taken from the stream, and a sync that finds nothing new
 * books nothing.
 */
/**
 * @param  array<string, int>  $balances  read on every getAccountInfo() call
 */
function custodianSyncService(string $externalId, array &$balances): BalanceSynchronizationService
{
    $connector = Mockery::mock(ICustodianConnector::class);
    $connector->shouldReceive('isAvailable')->andReturnTrue();
    $connector->shouldReceive('getAccountInfo')->with($externalId)
        ->andReturnUsing(function () use ($externalId, &$balances) {
            return new AccountInfo(accountId: $externalId, name: 'Mock Account', status: 'active', balances: $balances);
        });

    $registry = Mockery::mock(CustodianRegistry::class);
    $registry->shouldReceive('getConnector')->with('mock')->andReturn($connector);

    return new BalanceSynchronizationService($registry, app(LedgerPostingService::class));
}

/**
 * @return array{0: Account, 1: CustodianAccount}
 */
function custodianSyncFixture(): array
{
    Asset::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    $account = Account::factory()->create(['uuid' => (string) Str::uuid(), 'frozen' => false]);
    $custodian = CustodianAccount::factory()->create([
        'account_uuid'         => $account->uuid,
        'custodian_name'       => 'mock',
        'custodian_account_id' => 'ext-sync-1',
        'status'               => 'active',
        'last_synced_at'       => null,
    ]);

    return [$account, $custodian];
}

function custodianSyncRow(Account $account): int
{
    return (int) AccountBalance::query()->where('account_uuid', $account->uuid)->where('asset_code', 'USD')->value('balance');
}

function custodianSyncStream(Account $account): int
{
    return AssetTransactionAggregate::retrieve($account->uuid)->getBalance('USD');
}

it('a custodian sync raises the balance to the custodian figure once', function () {
    [$account, $custodian] = custodianSyncFixture();
    $balances = ['USD' => 7_500];
    $service = custodianSyncService('ext-sync-1', $balances);

    $synced = $service->synchronizeAccountBalance($custodian);
    expect($custodian->fresh()->sync_error)->toBeNull()
        ->and($synced)->toBeTrue();

    $custodian->update(['last_synced_at' => now()->subMinutes(10)]);
    expect($service->synchronizeAccountBalance($custodian->refresh()))->toBeTrue();

    $history = TransactionProjection::query()->where('account_uuid', $account->uuid)->get();

    expect(custodianSyncRow($account))->toBe(7_500)
        ->and(custodianSyncStream($account))->toBe(7_500)
        ->and($history)->toHaveCount(1)
        ->and($history->first()->type)->toBe('deposit')
        ->and($history->first()->reference)->toStartWith('custodian_sync:')
        ->and(LedgerPosting::query()->where('reference', 'like', 'custodian_sync:%')->count())->toBe(1);
});

it('a custodian sync lowers the balance to the custodian figure', function () {
    [$account, $custodian] = custodianSyncFixture();
    LedgerBalances::seed($account->uuid, 'USD', 10_000);
    $balances = ['USD' => 4_000];
    $service = custodianSyncService('ext-sync-1', $balances);

    expect($service->synchronizeAccountBalance($custodian))->toBeTrue();

    $history = TransactionProjection::query()->where('account_uuid', $account->uuid)->get();

    expect(custodianSyncRow($account))->toBe(4_000)
        ->and(custodianSyncStream($account))->toBe(4_000)
        ->and($history)->toHaveCount(1)
        ->and($history->first()->type)->toBe('withdrawal')
        ->and((int) $history->first()->amount)->toBe(6_000);
});

it('a custodian sync follows a later change of the custodian figure', function () {
    [$account, $custodian] = custodianSyncFixture();
    $balances = ['USD' => 2_000];
    $service = custodianSyncService('ext-sync-1', $balances);

    $service->synchronizeAccountBalance($custodian);

    $balances = ['USD' => 3_500];
    $custodian->update(['last_synced_at' => now()->subMinutes(10)]);
    expect($service->synchronizeAccountBalance($custodian->refresh()))->toBeTrue();

    expect(custodianSyncRow($account))->toBe(3_500)
        ->and(custodianSyncStream($account))->toBe(3_500)
        ->and(LedgerPosting::query()->where('reference', 'like', 'custodian_sync:%')->count())->toBe(2);
});
