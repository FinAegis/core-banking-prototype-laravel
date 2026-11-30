<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Custodian;

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\Ledger\LedgerPostingService;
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
use Mockery;

// A custodian sync on real MySQL: the custodian account row lives on the
// default connection, the stream, balances and history on the tenant
// connection. The sync no longer wraps the postings in a default-connection
// DB::transaction (the multi-connection self-deadlock rule), and it books the
// difference to the custodian figure once.
it('syncs a custodian balance through the ledger on the tenant connection', function (): void {
    Asset::factory()->create(['code' => 'USD', 'name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    $account = Account::factory()->create(['uuid' => (string) Str::uuid(), 'frozen' => false]);
    $custodian = CustodianAccount::create([
        'account_uuid'         => $account->uuid,
        'custodian_name'       => 'mock',
        'custodian_account_id' => 'ext-mc-1',
        'status'               => 'active',
    ]);

    $connector = Mockery::mock(ICustodianConnector::class);
    $connector->shouldReceive('isAvailable')->andReturnTrue();
    $connector->shouldReceive('getAccountInfo')->with('ext-mc-1')
        ->andReturn(new AccountInfo(accountId: 'ext-mc-1', name: 'Mock', status: 'active', balances: ['USD' => 4_200]));
    $registry = Mockery::mock(CustodianRegistry::class);
    $registry->shouldReceive('getConnector')->with('mock')->andReturn($connector);

    $service = new BalanceSynchronizationService($registry, app(LedgerPostingService::class));

    expect($service->synchronizeAccountBalance($custodian))->toBeTrue();
    $custodian->update(['last_synced_at' => now()->subMinutes(10)]);
    expect($service->synchronizeAccountBalance($custodian->refresh()))->toBeTrue();

    $row = (int) AccountBalance::query()->where('account_uuid', $account->uuid)->where('asset_code', 'USD')->value('balance');

    expect($custodian->refresh()->sync_status)->toBe('success')
        ->and($row)->toBe(4_200)
        ->and(AssetTransactionAggregate::retrieve($account->uuid)->getBalance('USD'))->toBe(4_200)
        ->and(TransactionProjection::query()->where('account_uuid', $account->uuid)->count())->toBe(1);
});
