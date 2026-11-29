<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Account;

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\Events\AssetBalanceAligned;
use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Asset\Models\Asset;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Spatie\EventSourcing\EventSerializers\EventSerializer;

// LedgerPostingService against real MySQL, where the account stream, the
// balances and the history live on the tenant connection, a separate session
// from the default one. The race test appends to the stream from a third
// session while a posting is under way, as a second worker would.
beforeEach(function (): void {
    Asset::factory()->create(['code' => 'USD', 'name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
});

function mcLedgerRow(Account $account): int
{
    return (int) AccountBalance::query()->where('account_uuid', $account->uuid)->where('asset_code', 'USD')->value('balance');
}

function mcLedgerTransfer(string $reference, Account $from, Account $to, int $amount): PostingRequest
{
    return new PostingRequest($reference, 'transfer', [
        new PostingLeg($from->uuid, 'USD', -$amount, 'transfer_out', 'Transfer out', $to->uuid),
        new PostingLeg($to->uuid, 'USD', $amount, 'transfer_in', 'Transfer in', $from->uuid),
    ]);
}

function mcLedgerFund(Account $account, int $amount): void
{
    app(LedgerPostingService::class)->post(new PostingRequest('mc_fund:' . Str::uuid(), 'deposit', [
        new PostingLeg($account->uuid, 'USD', $amount, 'deposit', 'Test funding'),
    ]));
}

it('books a transfer on the tenant connection: stream, balances, history and posting together', function (): void {
    $from = Account::factory()->create(['uuid' => (string) Str::uuid(), 'frozen' => false]);
    $to = Account::factory()->create(['uuid' => (string) Str::uuid(), 'frozen' => false]);
    mcLedgerFund($from, 1_000);

    $posting = app(LedgerPostingService::class)->post(mcLedgerTransfer('mc_transfer:1', $from, $to, 300));
    $again = app(LedgerPostingService::class)->post(mcLedgerTransfer('mc_transfer:1', $from, $to, 300));

    expect($again->alreadyPosted)->toBeTrue()
        ->and(mcLedgerRow($from))->toBe(700)
        ->and(mcLedgerRow($to))->toBe(300)
        ->and(AssetTransactionAggregate::retrieve($from->uuid)->getBalance('USD'))->toBe(700)
        ->and(TransactionProjection::query()->where('transaction_group_uuid', $posting->uuid)->count())->toBe(2)
        ->and(LedgerPosting::query()->where('reference', 'mc_transfer:1')->count())->toBe(1);
});

it('retries on the fresh stream when another session moved it, and refuses what no longer fits', function (): void {
    $from = Account::factory()->create(['uuid' => (string) Str::uuid(), 'frozen' => false]);
    $to = Account::factory()->create(['uuid' => (string) Str::uuid(), 'frozen' => false]);
    mcLedgerFund($from, 1_000);

    config(['database.connections.mc_race' => config('database.connections.tenant')]);
    DB::purge('mc_race');

    $sender = $from->uuid;
    McRacingAggregate::$race = function (string $uuid) use ($sender): void {
        // Aggregates persist in uuid order; race on the sender's stream only.
        if ($uuid !== $sender) {
            return;
        }
        McRacingAggregate::$race = null;

        // A second worker's event, committed on its own session.
        $race = DB::connection('mc_race');
        $latest = $race->table('transactions')->where('aggregate_uuid', $uuid)->orderByDesc('aggregate_version')->first();
        expect($latest)->not->toBeNull();
        assert($latest !== null);
        $version = (int) $latest->aggregate_version + 1;
        $metaData = json_decode((string) $latest->meta_data, true);
        $metaData['aggregate-root-version'] = $version;

        $race->table('transactions')->insert([
            'aggregate_uuid'    => $uuid,
            'aggregate_version' => $version,
            'event_version'     => 1,
            'event_class'       => 'asset_balance_aligned',
            'event_properties'  => app(EventSerializer::class)->serialize(new AssetBalanceAligned('USD', -600)),
            'meta_data'         => json_encode($metaData),
            'created_at'        => now(),
        ]);
    };
    app()->bind(AssetTransactionAggregate::class, McRacingAggregate::class);

    try {
        app(LedgerPostingService::class)->post(mcLedgerTransfer('mc_transfer:2', $from, $to, 700));
        $this->fail('InsufficientFunds was not thrown');
    } catch (InsufficientFunds $e) {
        expect($e->available)->toBe(400);
    }

    expect(McRacingAggregate::$race)->toBeNull()
        ->and(mcLedgerRow($to))->toBe(0)
        ->and(LedgerPosting::query()->where('reference', 'mc_transfer:2')->exists())->toBeFalse()
        ->and(TransactionProjection::query()->where('reference', 'mc_transfer:2')->exists())->toBeFalse();
});

class McRacingAggregate extends AssetTransactionAggregate
{
    public static ?Closure $race = null;

    public function persistForPosting(): LazyCollection
    {
        if (self::$race !== null) {
            (self::$race)($this->uuid());
        }

        return parent::persistForPosting();
    }
}
