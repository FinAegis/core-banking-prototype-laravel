<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\Aggregates\TransactionAggregate;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Events\AssetBalanceAdded;
use App\Domain\Account\Events\AssetBalanceSubtracted;
use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\Exceptions\PostingConflict;
use App\Domain\Account\Ledger\Exceptions\PostingRefused;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Account\Repositories\TransactionRepository;
use App\Domain\Asset\Models\Asset;
use Closure;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Spatie\EventSourcing\Projectionist;
use Spatie\EventSourcing\StoredEvents\HandleStoredEventJob;
use Spatie\EventSourcing\StoredEvents\StoredEvent;

/*
 * The account's event stream (AssetTransactionAggregate) is the truth for a
 * balance, and account_balances is its projection. LedgerPostingService is the
 * one way to change a balance: it records the events, the projection, the
 * history and the posting reference in one transaction.
 */

beforeEach(function (): void {
    Asset::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    Asset::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
});

function postingAccount(bool $frozen = false): Account
{
    return Account::factory()->create(['uuid' => (string) Str::uuid(), 'frozen' => $frozen]);
}

function postingRow(Account $account, string $asset = 'USD'): int
{
    return (int) AccountBalance::query()->where('account_uuid', $account->uuid)->where('asset_code', $asset)->value('balance');
}

function postingAggregate(Account $account, string $asset = 'USD'): int
{
    return AssetTransactionAggregate::retrieve($account->uuid)->getBalance($asset);
}

function fundPosting(Account $account, int $amount, string $asset = 'USD'): void
{
    app(LedgerPostingService::class)->post(new PostingRequest(
        reference: 'test_fund:' . Str::uuid(),
        kind: 'deposit',
        legs: [new PostingLeg($account->uuid, $asset, $amount, 'deposit', 'Test funding')],
    ));
}

function transferRequest(string $reference, Account $from, Account $to, int $amount, string $asset = 'USD'): PostingRequest
{
    return new PostingRequest(
        reference: $reference,
        kind: 'transfer',
        legs: [
            new PostingLeg($from->uuid, $asset, -$amount, 'transfer_out', 'Transfer out', $to->uuid),
            new PostingLeg($to->uuid, $asset, $amount, 'transfer_in', 'Transfer in', $from->uuid),
        ],
    );
}

it('books a transfer once: aggregates, balances and two history rows move, one posting', function (): void {
    $from = postingAccount();
    $to = postingAccount();
    fundPosting($from, 1_000);

    $posting = app(LedgerPostingService::class)->post(transferRequest('test_transfer:1', $from, $to, 300));

    expect($posting->alreadyPosted)->toBeFalse()
        ->and($posting->reference)->toBe('test_transfer:1')
        ->and(postingAggregate($from))->toBe(700)
        ->and(postingAggregate($to))->toBe(300)
        ->and(postingRow($from))->toBe(700)
        ->and(postingRow($to))->toBe(300)
        ->and(LedgerPosting::query()->where('reference', 'test_transfer:1')->count())->toBe(1);

    $history = TransactionProjection::query()->where('transaction_group_uuid', $posting->uuid)->get();
    expect($history)->toHaveCount(2)
        ->and($history->pluck('type')->sort()->values()->all())->toBe(['transfer_in', 'transfer_out'])
        ->and($history->pluck('reference')->unique()->all())->toBe(['test_transfer:1']);

    $subtracted = app(TransactionRepository::class)->retrieveAll($from->uuid)
        ->first(fn (StoredEvent $e): bool => $e->event instanceof AssetBalanceSubtracted);
    expect($subtracted->event->metadata['reference'] ?? null)->toBe('test_transfer:1');
});

it('returns the existing posting for a repeated reference without moving money', function (): void {
    $from = postingAccount();
    $to = postingAccount();
    fundPosting($from, 1_000);
    $service = app(LedgerPostingService::class);

    $first = $service->post(transferRequest('test_transfer:2', $from, $to, 300));
    $second = $service->post(transferRequest('test_transfer:2', $from, $to, 300));

    expect($second->alreadyPosted)->toBeTrue()
        ->and($second->uuid)->toBe($first->uuid)
        ->and(postingAggregate($from))->toBe(700)
        ->and(postingRow($to))->toBe(300)
        ->and(TransactionProjection::query()->where('reference', 'test_transfer:2')->count())->toBe(2)
        ->and($service->find('test_transfer:2')?->uuid)->toBe($first->uuid)
        ->and($service->find('test_transfer:missing'))->toBeNull();
});

it('throws PostingConflict when a reference is reused with different legs', function (): void {
    $from = postingAccount();
    $to = postingAccount();
    fundPosting($from, 1_000);
    $service = app(LedgerPostingService::class);

    $service->post(transferRequest('test_transfer:3', $from, $to, 300));

    expect(fn () => $service->post(transferRequest('test_transfer:3', $from, $to, 301)))
        ->toThrow(PostingConflict::class);
    expect(postingAggregate($from))->toBe(700);
});

it('refuses a transfer to the same account and asset', function (): void {
    $account = postingAccount();
    fundPosting($account, 1_000);

    expect(fn () => app(LedgerPostingService::class)->post(transferRequest('test_transfer:4', $account, $account, 300)))
        ->toThrow(PostingRefused::class);
    expect(postingAggregate($account))->toBe(1_000)
        ->and(LedgerPosting::query()->where('reference', 'test_transfer:4')->exists())->toBeFalse();
});

it('throws InsufficientFunds from the aggregate balance, even when the row shows more, and changes nothing', function (): void {
    $from = postingAccount();
    $to = postingAccount();
    fundPosting($from, 100);
    // A row changed outside the stream must not be spendable.
    AccountBalance::query()->where('account_uuid', $from->uuid)->where('asset_code', 'USD')->update(['balance' => 5_000]);

    try {
        app(LedgerPostingService::class)->post(transferRequest('test_transfer:5', $from, $to, 300));
        $this->fail('InsufficientFunds was not thrown');
    } catch (InsufficientFunds $e) {
        expect($e->assetCode)->toBe('USD')->and($e->available)->toBe(100);
    }

    expect(postingAggregate($from))->toBe(100)
        ->and(postingRow($from))->toBe(5_000)
        ->and(postingRow($to))->toBe(0)
        ->and(LedgerPosting::query()->where('reference', 'test_transfer:5')->exists())->toBeFalse()
        ->and(TransactionProjection::query()->where('reference', 'test_transfer:5')->exists())->toBeFalse();
});

it('refuses a frozen account', function (): void {
    $from = postingAccount();
    $to = postingAccount(frozen: true);
    fundPosting($from, 1_000);

    expect(fn () => app(LedgerPostingService::class)->post(transferRequest('test_transfer:6', $from, $to, 300)))
        ->toThrow(PostingRefused::class);
    expect(postingAggregate($from))->toBe(1_000);
});

it('credits a deposit to a frozen account, since the money was already received', function (): void {
    $account = postingAccount(frozen: true);

    app(LedgerPostingService::class)->post(new PostingRequest('test_deposit:frozen', 'deposit', [
        new PostingLeg($account->uuid, 'USD', 400, 'deposit', 'Card deposit'),
    ]));

    expect(postingAggregate($account))->toBe(400)->and(postingRow($account))->toBe(400);

    expect(fn () => app(LedgerPostingService::class)->post(new PostingRequest('test_withdrawal:frozen', 'withdrawal', [
        new PostingLeg($account->uuid, 'USD', -100, 'withdrawal', 'Withdrawal'),
    ])))->toThrow(PostingRefused::class);
});

it('records an align leg on the aggregate without changing the row or writing history', function (): void {
    $account = postingAccount();
    AccountBalance::query()->create(['account_uuid' => $account->uuid, 'asset_code' => 'EUR', 'balance' => 2_500]);

    $posting = app(LedgerPostingService::class)->post(new PostingRequest(
        reference: 'align:' . $account->uuid . ':EUR:0',
        kind: 'align',
        legs: [new PostingLeg($account->uuid, 'EUR', 2_500, 'align', 'Aligned to the recorded balance')],
    ));

    expect(postingAggregate($account, 'EUR'))->toBe(2_500)
        ->and(postingRow($account, 'EUR'))->toBe(2_500)
        ->and(TransactionProjection::query()->where('transaction_group_uuid', $posting->uuid)->exists())->toBeFalse();
});

it('retries when the aggregate version moved during the posting', function (): void {
    $from = postingAccount();
    $to = postingAccount();
    fundPosting($from, 1_000);

    RacingPostingAggregate::$race = function (string $uuid): void {
        // Another writer appends to the same stream between retrieve and persist.
        RacingPostingAggregate::$race = null;
        RacingPostingAggregate::$attempts++;
        AssetTransactionAggregate::retrieve($uuid)->credit('USD', 1)->persist();
    };
    app()->bind(AssetTransactionAggregate::class, RacingPostingAggregate::class);

    app(LedgerPostingService::class)->post(transferRequest('test_transfer:7', $from, $to, 300));

    expect(RacingPostingAggregate::$attempts)->toBe(1)
        ->and(postingRow($to))->toBe(300)
        ->and(postingAggregate($from))->toBe(postingRow($from))
        ->and(LedgerPosting::query()->where('reference', 'test_transfer:7')->count())->toBe(1);
});

it('a queued AccountProjector delivery of a posted event changes nothing', function (): void {
    $account = postingAccount();
    fundPosting($account, 1_000);

    $credit = app(TransactionRepository::class)->retrieveAll($account->uuid)
        ->first(fn (StoredEvent $e): bool => $e->event instanceof AssetBalanceAdded);
    HandleStoredEventJob::createForEvent($credit, [])->handle(app(Projectionist::class));

    expect(postingRow($account))->toBe(1_000);
});

it('counts the legacy USD Money events in the stream as USD', function (): void {
    $account = postingAccount();

    TransactionAggregate::retrieve($account->uuid)->credit(new Money(500))->persist();
    TransactionAggregate::retrieve($account->uuid)->debit(new Money(200))->persist();
    fundPosting($account, 50);

    expect(postingAggregate($account))->toBe(350);
});

class RacingPostingAggregate extends AssetTransactionAggregate
{
    public static ?Closure $race = null;

    public static int $attempts = 0;

    public function persistForPosting(): LazyCollection
    {
        if (self::$race !== null) {
            (self::$race)($this->uuid());
        }

        return parent::persistForPosting();
    }
}
