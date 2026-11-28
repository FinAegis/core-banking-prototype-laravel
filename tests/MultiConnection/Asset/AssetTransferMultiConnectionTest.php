<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Asset;

use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Asset\Aggregates\AssetTransactionAggregate;
use App\Domain\Asset\Aggregates\AssetTransferAggregate;
use App\Domain\Asset\Events\AssetTransactionCreated;
use App\Domain\Asset\Events\AssetTransferCompleted;
use App\Domain\Asset\Models\Asset;
use App\Domain\Asset\Projectors\AssetTransferProjector;
use App\Domain\Asset\Services\AssetTransferBooking;
use App\Domain\Asset\Services\AssetTransferService;
use Illuminate\Support\Str;
use Spatie\EventSourcing\Projectionist;
use Spatie\EventSourcing\StoredEvents\Repositories\StoredEventRepository;
use Spatie\EventSourcing\StoredEvents\StoredEvent;
use Tests\Support\LedgerBalances;

// Asset transfers move their money through AssetTransferBooking (the account
// streams and the balances on the tenant connection) before the completed
// record is stored on the default connection. On SQLite both are one
// database, which hides connection mix-ups, missing NOT NULL values
// (transaction_projections.hash) and non-UUID aggregate ids. This runs the
// bookings against real MySQL with separate sessions.
beforeEach(function (): void {
    Asset::factory()->create(['code' => 'USD', 'name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    Asset::factory()->create(['code' => 'EUR', 'name' => 'Euro', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
});

function mcBalance(Account $account, string $asset): int
{
    return (int) AccountBalance::query()->where('account_uuid', $account->uuid)->where('asset_code', $asset)->value('balance');
}

/** @param class-string $eventClass */
function mcStoredEvent(string $aggregateUuid, string $eventClass): StoredEvent
{
    $storedEvent = app(StoredEventRepository::class)
        ->retrieveAll($aggregateUuid)
        ->first(fn (StoredEvent $storedEvent): bool => $storedEvent->event instanceof $eventClass);

    expect($storedEvent)->toBeInstanceOf(StoredEvent::class);

    return $storedEvent;
}

it('books a same-account conversion with balances and history on the tenant connection', function (): void {
    $account = Account::factory()->create(['uuid' => (string) Str::uuid()]);
    LedgerBalances::seed($account->uuid, 'USD', 10_000);
    $transferId = (string) Str::uuid();

    app(AssetTransferBooking::class)->book($transferId, $account->uuid, $account->uuid, 'USD', 'EUR', 10_000, 2_900, 0.29, 'Wallet currency conversion');

    expect(mcBalance($account, 'USD'))->toBe(0)
        ->and(mcBalance($account, 'EUR'))->toBe(2_900)
        ->and(AssetTransferAggregate::retrieve($transferId)->getStatus())->toBe('completed')
        ->and(TransactionProjection::query()->where('account_uuid', $account->uuid)->where('reference', AssetTransferBooking::reference($transferId))->count())->toBe(2);
});

it('moves both balances for a service transfer under real multi-session topology', function (): void {
    $from = Account::factory()->create(['uuid' => (string) Str::uuid()]);
    $to = Account::factory()->create(['uuid' => (string) Str::uuid()]);
    LedgerBalances::seed($from->uuid, 'USD', 5_000);

    app(AssetTransferService::class)->transfer((string) $from->uuid, (string) $to->uuid, 'USD', '25.00');

    expect(mcBalance($from, 'USD'))->toBe(2_500)
        ->and(mcBalance($to, 'USD'))->toBe(2_500);
});

// A second delivery or a replay of the completed event must not move money:
// the projector only logs, and the money moved once through the booking.
it('books a transfer once when its completion is delivered again and replayed', function (): void {
    $from = Account::factory()->create(['uuid' => (string) Str::uuid()]);
    $to = Account::factory()->create(['uuid' => (string) Str::uuid()]);
    LedgerBalances::seed($from->uuid, 'USD', 10_000);
    $transferId = (string) Str::uuid();

    app(AssetTransferBooking::class)->book($transferId, $from->uuid, $to->uuid, 'USD', 'USD', 2_500, 2_500, 1.0);
    app(AssetTransferBooking::class)->book($transferId, $from->uuid, $to->uuid, 'USD', 'USD', 2_500, 2_500, 1.0);

    $completed = mcStoredEvent($transferId, AssetTransferCompleted::class);
    app(Projectionist::class)->handleWithSyncEventHandlers($completed);
    app(Projectionist::class)->replay(collect([app(AssetTransferProjector::class)]), aggregateUuid: $transferId);

    expect(mcBalance($from, 'USD'))->toBe(7_500)
        ->and(mcBalance($to, 'USD'))->toBe(2_500)
        ->and(TransactionProjection::query()->where('reference', AssetTransferBooking::reference($transferId))->count())->toBe(2);
});

it('credits an asset deposit and writes its history once when it is delivered again', function (): void {
    $account = Account::factory()->create(['uuid' => (string) Str::uuid()]);
    $aggregateUuid = (string) Str::uuid();

    AssetTransactionAggregate::retrieve($aggregateUuid)
        ->credit(new AccountUuid($account->uuid), 'USD', new Money(1_000))
        ->persist();

    $created = mcStoredEvent($aggregateUuid, AssetTransactionCreated::class);
    app(Projectionist::class)->handleWithSyncEventHandlers($created);
    app(Projectionist::class)->handleWithSyncEventHandlers($created);

    expect(mcBalance($account, 'USD'))->toBe(1_000)
        ->and(TransactionProjection::query()->where('account_uuid', $account->uuid)->count())->toBe(1);
});
