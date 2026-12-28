<?php

declare(strict_types=1);

use App\Domain\Account\Aggregates\LedgerAggregate;
use App\Domain\Account\Aggregates\TransactionAggregate;
use App\Domain\Account\Aggregates\TransferAggregate;
use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Snapshots\LedgerSnapshot;
use App\Domain\Account\Snapshots\TransactionSnapshot;
use App\Domain\Account\Snapshots\TransferSnapshot;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function streamOfDeposits(int $events): string
{
    $uuid = (string) Account::factory()->create()->uuid;
    $aggregate = TransactionAggregate::retrieve($uuid);
    for ($i = 0; $i < $events; $i++) {
        $aggregate->credit(new Money(100));
    }
    $aggregate->persist();

    return $uuid;
}

it('makes a snapshot of a transaction stream that is long enough', function (): void {
    $long = streamOfDeposits(100);
    streamOfDeposits(99);

    $this->artisan('snapshot:create --type=transaction')
        ->expectsOutput('Created 1 transaction snapshots.')
        ->assertSuccessful();

    expect(TransactionSnapshot::query()->pluck('aggregate_uuid')->all())->toBe([$long])
        ->and(TransactionAggregate::retrieve($long)->balance)->toBe(10000);
});

it('makes snapshots of short streams of every type when forced', function (): void {
    Queue::fake(); // the phone notification about a transfer waits in a queue
    $deposit = streamOfDeposits(1);
    $transfer = (string) Str::uuid();
    TransferAggregate::retrieve($transfer)
        ->transfer(new AccountUuid((string) Account::factory()->create()->uuid), new AccountUuid((string) Account::factory()->create()->uuid), new Money(100))
        ->persist();
    $ledger = (string) Account::factory()->create()->uuid;
    LedgerAggregate::retrieve($ledger)->freezeAccount('Check')->persist();

    $this->artisan('snapshot:create')->expectsOutput('Created 0 ledger snapshots.')->assertSuccessful();
    $this->artisan('snapshot:create --force')->assertSuccessful();

    expect(TransactionSnapshot::query()->pluck('aggregate_uuid')->all())->toContain($deposit)
        ->and(TransferSnapshot::query()->pluck('aggregate_uuid')->all())->toContain($transfer)
        ->and(LedgerSnapshot::query()->pluck('aggregate_uuid')->all())->toContain($ledger);
});

it('makes a snapshot of one account only', function (): void {
    $wanted = streamOfDeposits(2);
    streamOfDeposits(2);

    $this->artisan("snapshot:create --type=transaction --force --account={$wanted}")
        ->expectsOutput('Created 1 transaction snapshots.')
        ->assertSuccessful();

    expect(TransactionSnapshot::query()->pluck('aggregate_uuid')->all())->toBe([$wanted]);
});

it('refuses an unknown type', function (): void {
    $this->artisan('snapshot:create --type=invalid')
        ->expectsOutput("Unknown snapshot type 'invalid'. Use transaction, transfer, ledger or all.")
        ->assertFailed();
});
