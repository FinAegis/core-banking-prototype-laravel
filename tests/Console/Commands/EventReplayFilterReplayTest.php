<?php

declare(strict_types=1);

namespace Tests\Console\Commands;

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Asset\Events\AssetTransactionCreated;
use App\Domain\Asset\Models\Asset;
use App\Domain\Asset\Projectors\AssetTransactionProjector;
use App\Domain\Asset\Services\AssetTransactionBooking;
use App\Domain\Asset\Services\AssetTransferBooking;
use App\Domain\Shared\EventSourcing\AppliedStoredEvents;
use App\Domain\Shared\EventSourcing\ClaimsAppliedStoredEvents;
use App\Domain\Shared\EventSourcing\StoredEventReplayer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;
use Tests\Support\LedgerBalances;

/*
 * event:replay used to ignore --event-type and --aggregate-id: it replayed every
 * stored event through every chosen projector. It now replays only the matching
 * events. To see which events a replay applies, these tests delete the claims
 * in applied_stored_events, as for events stored before the claims existed.
 */

const REPLAY_CONFIRMATION = 'This will replay events through projectors. Continue?';

beforeEach(function (): void {
    Cache::flush();
    Asset::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
});

function replayCommandAccount(int $usd): Account
{
    $account = Account::factory()->create(['uuid' => (string) Str::uuid(), 'frozen' => false]);
    AccountBalance::query()->create(['account_uuid' => $account->uuid, 'asset_code' => 'USD', 'balance' => $usd]);

    return $account;
}

function replayCommandUsd(Account $account): int
{
    return (int) AccountBalance::query()->where('account_uuid', $account->uuid)->where('asset_code', 'USD')->value('balance');
}

function replayCommandCredit(Account $account, int $amount): string
{
    // The money moves through the account stream; the record is the
    // AssetTransactionCreated stored event these tests replay.
    $aggregateUuid = (string) Str::uuid();
    app(AssetTransactionBooking::class)->deposit($aggregateUuid, $account->uuid, 'USD', $amount, 'Test deposit');

    return $aggregateUuid;
}

function replayCommandForgetAllClaims(): void
{
    DB::table(AppliedStoredEvents::TABLE)->delete();
}

it('replays only the events of the given aggregate', function (): void {
    $first = replayCommandAccount(0);
    $second = replayCommandAccount(0);
    $firstCredit = replayCommandCredit($first, 1_000);
    replayCommandCredit($second, 400);
    /** @var \Mockery\MockInterface $log */
    $log = Log::spy();

    $this->artisan('event:replay', ['--projector' => AssetTransactionProjector::class, '--aggregate-id' => $firstCredit])
        ->expectsConfirmation(REPLAY_CONFIRMATION, 'yes')
        ->assertSuccessful();

    // Only the first record is replayed (the projector logs it), and
    // replaying a record moves no money.
    $log->shouldHaveReceived('info')->with('Asset transaction recorded', Mockery::on(fn (array $context): bool => $context['account_uuid'] === $first->uuid))->once();
    $log->shouldNotHaveReceived('info', ['Asset transaction recorded', Mockery::on(fn (array $context): bool => $context['account_uuid'] === $second->uuid)]);
    expect(replayCommandUsd($first))->toBe(1_000)
        ->and(replayCommandUsd($second))->toBe(400);
});

it('replays only the events of the given type', function (): void {
    $from = replayCommandAccount(10_000);
    $to = replayCommandAccount(0);
    replayCommandCredit($from, 1_000);
    LedgerBalances::align($from->uuid, 'USD');
    $transferId = (string) Str::uuid();
    app(AssetTransferBooking::class)->book($transferId, $from->uuid, $to->uuid, 'USD', 'USD', 2_500, 2_500, 1.0);
    expect(replayCommandUsd($from))->toBe(8_500);
    replayCommandForgetAllClaims();

    $this->artisan('event:replay', ['--event-type' => 'AssetTransferCompleted'])
        ->expectsConfirmation(REPLAY_CONFIRMATION, 'yes')
        ->expectsOutputToContain('Filtered events to replay: 1')
        ->assertSuccessful();

    // Only the completed transfer is replayed, and it moves no money: the
    // transfer's money moved through the account streams when it was booked.
    expect(replayCommandUsd($from))->toBe(8_500)
        ->and(replayCommandUsd($to))->toBe(2_500);
});

it('replays nothing when no stored event matches', function (): void {
    $account = replayCommandAccount(0);
    $credit = replayCommandCredit($account, 1_000);
    replayCommandForgetAllClaims();

    $this->artisan('event:replay', ['--aggregate-id' => $credit, '--from' => now()->addDay()->toDateString()])
        ->expectsConfirmation(REPLAY_CONFIRMATION, 'yes')
        ->expectsOutputToContain('No events match the provided filters.')
        ->assertSuccessful();

    expect(replayCommandUsd($account))->toBe(1_000);
});

it('changes nothing when a full replay runs over projectors that keep their state', function (): void {
    $account = replayCommandAccount(0);
    replayCommandCredit($account, 1_000);

    $this->artisan('event:replay', ['--projector' => AssetTransactionProjector::class])
        ->expectsConfirmation(REPLAY_CONFIRMATION, 'yes')
        ->assertSuccessful();

    // AssetTransactionProjector only logs: the deposit's money moved through
    // the account stream, so the replay changes nothing and claims nothing.
    expect(replayCommandUsd($account))->toBe(1_000)
        ->and(DB::table(AppliedStoredEvents::TABLE)->where('projection', 'asset_transaction')->count())->toBe(0);
});

/**
 * A projector that resets its state on replay, as a rebuildable projection
 * would. It counts the events it applies, under a claim like the balance
 * projectors.
 */
final class ResettingReplayFixtureProjector extends Projector implements ClaimsAppliedStoredEvents
{
    public static int $applied = 0;

    public static int $resets = 0;

    public function onAssetTransactionCreated(AssetTransactionCreated $event): void
    {
        DB::transaction(function () use ($event): void {
            if (AppliedStoredEvents::claim(DB::connection(), 'replay_fixture', $event)) {
                self::$applied++;
            }
        });
    }

    public function resetState(?string $aggregateUuid = null): void
    {
        self::$resets++;
    }

    public function forgetAppliedStoredEvents(?array $storedEventIds = null): void
    {
        AppliedStoredEvents::forget(DB::connection(), 'replay_fixture', $storedEventIds);
    }
}

it('forgets the claims of a projector whose state the replay resets, so the rebuild applies every event again', function (): void {
    $account = replayCommandAccount(0);
    replayCommandCredit($account, 100);
    replayCommandCredit($account, 200);
    $fixture = new ResettingReplayFixtureProjector();
    ResettingReplayFixtureProjector::$applied = 0;
    ResettingReplayFixtureProjector::$resets = 0;

    app(StoredEventReplayer::class)->replay(collect([$fixture]));
    app(StoredEventReplayer::class)->replay(collect([$fixture]));

    expect(ResettingReplayFixtureProjector::$resets)->toBe(2)
        ->and(ResettingReplayFixtureProjector::$applied)->toBe(4)
        ->and(DB::table(AppliedStoredEvents::TABLE)->where('projection', 'replay_fixture')->count())->toBe(2);
});

it('forgets only the claims of the replayed aggregate', function (): void {
    $account = replayCommandAccount(0);
    $first = replayCommandCredit($account, 100);
    replayCommandCredit($account, 200);
    $fixture = new ResettingReplayFixtureProjector();
    app(StoredEventReplayer::class)->replay(collect([$fixture]));
    ResettingReplayFixtureProjector::$applied = 0;

    app(StoredEventReplayer::class)->replay(collect([$fixture]), $first);

    expect(ResettingReplayFixtureProjector::$applied)->toBe(1)
        ->and(DB::table(AppliedStoredEvents::TABLE)->where('projection', 'replay_fixture')->count())->toBe(2);
});
