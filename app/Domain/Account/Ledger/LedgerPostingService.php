<?php

declare(strict_types=1);

namespace App\Domain\Account\Ledger;

use App\Domain\Account\Actions\CreditAccount;
use App\Domain\Account\Actions\DebitAccount;
use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\Events\AssetBalanceAdded;
use App\Domain\Account\Events\AssetBalanceSubtracted;
use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\Exceptions\PostingConflict;
use App\Domain\Account\Ledger\Exceptions\PostingRefused;
use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Models\Transaction;
use App\Domain\Account\Models\TransactionProjection;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Spatie\EventSourcing\AggregateRoots\Exceptions\CouldNotPersistAggregate;
use Spatie\EventSourcing\StoredEvents\StoredEvent;
use Throwable;

/**
 * The one way to change a custodial balance.
 *
 * The account's event stream (AssetTransactionAggregate) decides whether there
 * is enough money; account_balances is its projection. One posting records
 * the stream events of all its legs, the projection, one history row per leg
 * and the posting row in one transaction on the balances' (tenant) connection.
 * The reference is unique, so a retried caller books nothing twice.
 *
 * Two writers on one account are kept apart by the event store: the second
 * one's stream version is stale, its transaction rolls back, and the posting
 * is tried again on the fresh stream (up to five times). Event handlers (the
 * queued AccountProjector, the snapshot reactor) run after the commit; the
 * projector finds the stored event already applied and changes nothing.
 *
 * Never call this inside a DB::transaction() on the default connection (the
 * multi-connection deadlock rule).
 */
final class LedgerPostingService
{
    use DetectsConcurrencyErrors;

    private const int MAX_ATTEMPTS = 5;

    public function post(PostingRequest $request): Posting
    {
        $this->assertWellFormed($request);

        $connection = (new AccountBalance())->getConnection();
        $this->assertOneConnection($connection);

        $fingerprint = $request->fingerprint();
        // A deadlock ends an enclosing transaction too, so it is retried only
        // when this posting is the outermost transaction.
        $outermost = $connection->transactionLevel() === 0;

        $attempt = 0;
        while (true) {
            $attempt++;

            try {
                /** @var array{0: Posting, 1: list<StoredEvent>} $booked */
                $booked = $connection->transaction(fn (): array => $this->book($connection, $request, $fingerprint));

                break;
            } catch (InsufficientFunds $refused) {
                $this->recordLimitHit($refused->accountUuid);

                throw $refused;
            } catch (CouldNotPersistAggregate $stale) {
                if ($attempt >= self::MAX_ATTEMPTS) {
                    throw $stale;
                }
            } catch (Throwable $e) {
                if ($attempt >= self::MAX_ATTEMPTS || ! $outermost || ! $this->causedByConcurrencyError($e)) {
                    throw $e;
                }
            }
        }

        [$posting, $storedEvents] = $booked;

        foreach ($storedEvents as $storedEvent) {
            $storedEvent->handleForAggregateRoot();
        }

        return $posting;
    }

    public function find(string $reference): ?Posting
    {
        /** @var LedgerPosting|null $posting */
        $posting = LedgerPosting::query()->where('reference', $reference)->first();

        return $posting === null ? null : Posting::fromModel($posting, alreadyPosted: true);
    }

    /**
     * @return array{0: Posting, 1: list<StoredEvent>}
     */
    private function book(Connection $connection, PostingRequest $request, string $fingerprint): array
    {
        $uuid = (string) Str::uuid();

        $inserted = $connection->table('ledger_postings')->insertOrIgnore([
            'uuid'        => $uuid,
            'reference'   => $request->reference,
            'kind'        => $request->kind,
            'fingerprint' => $fingerprint,
            'legs'        => (string) json_encode(array_map(
                fn (PostingLeg $leg): array => $leg->toArray(),
                $request->legs
            )),
            'metadata'   => $request->metadata === [] ? null : (string) json_encode($request->metadata),
            'created_at' => now(),
        ]);

        if ($inserted === 0) {
            /** @var LedgerPosting $existing */
            $existing = LedgerPosting::query()->where('reference', $request->reference)->firstOrFail();

            if (! hash_equals($existing->fingerprint, $fingerprint)) {
                throw new PostingConflict("The reference {$request->reference} was booked before with different legs.");
            }

            return [Posting::fromModel($existing, alreadyPosted: true), []];
        }

        $this->assertAccountsOpen($request);

        $accountUuids = array_values(array_unique(array_map(
            fn (PostingLeg $leg): string => $leg->accountUuid,
            $request->legs
        )));
        sort($accountUuids);

        /** @var array<string, AssetTransactionAggregate> $aggregates */
        $aggregates = [];
        foreach ($accountUuids as $accountUuid) {
            $aggregates[$accountUuid] = AssetTransactionAggregate::retrieve($accountUuid);
        }

        foreach ($request->legs as $leg) {
            if ($request->kind === 'align' || $leg->delta > 0) {
                continue;
            }

            $available = $aggregates[$leg->accountUuid]->getBalance($leg->assetCode);
            if ($available + $leg->delta < 0) {
                throw new InsufficientFunds($leg->accountUuid, $leg->assetCode, $available, -$leg->delta);
            }
        }

        $metadata = ['reference' => $request->reference, 'posting_uuid' => $uuid];
        foreach ($request->legs as $leg) {
            $aggregate = $aggregates[$leg->accountUuid];

            match (true) {
                $request->kind === 'align' => $aggregate->align($leg->assetCode, $leg->delta, $metadata),
                $leg->delta > 0            => $aggregate->credit($leg->assetCode, $leg->delta, $metadata),
                default                    => $aggregate->debit($leg->assetCode, -$leg->delta, $metadata),
            };
        }

        /** @var list<StoredEvent> $storedEvents */
        $storedEvents = [];
        foreach ($aggregates as $aggregate) {
            foreach ($aggregate->persistForPosting() as $storedEvent) {
                $storedEvents[] = $storedEvent;
            }
        }

        foreach ($storedEvents as $storedEvent) {
            $event = $storedEvent->event;

            if ($event instanceof AssetBalanceAdded) {
                app(CreditAccount::class)($event);
            } elseif ($event instanceof AssetBalanceSubtracted) {
                app(DebitAccount::class)($event);
            }
        }

        if ($request->kind !== 'align') {
            foreach ($request->legs as $index => $leg) {
                TransactionProjection::query()->create([
                    'uuid'                   => (string) Str::uuid(),
                    'account_uuid'           => $leg->accountUuid,
                    'asset_code'             => $leg->assetCode,
                    'amount'                 => abs($leg->delta),
                    'type'                   => $leg->historyType,
                    'subtype'                => $leg->subtype,
                    'description'            => $leg->description,
                    'reference'              => $request->reference,
                    'hash'                   => hash('sha3-512', "{$uuid}:{$index}"),
                    'metadata'               => $request->metadata + ['posting_kind' => $request->kind],
                    'status'                 => 'completed',
                    'related_account_uuid'   => $leg->relatedAccountUuid,
                    'transaction_group_uuid' => $uuid,
                ]);
            }
        }

        return [new Posting($uuid, $request->reference, $request->kind, alreadyPosted: false), $storedEvents];
    }

    private function assertWellFormed(PostingRequest $request): void
    {
        $reference = $request->reference;
        if ($reference === '' || strlen($reference) > 100) {
            throw new PostingRefused('A posting reference must have 1 to 100 characters.');
        }

        if (! in_array($request->kind, PostingRequest::KINDS, true)) {
            throw new PostingRefused("Unknown posting kind: {$request->kind}");
        }

        $count = count($request->legs);
        if ($count < 1 || $count > 2) {
            throw new PostingRefused('A posting has one or two legs.');
        }

        if (in_array($request->kind, ['transfer', 'conversion'], true) && $count !== 2) {
            throw new PostingRefused("A {$request->kind} posting has two legs.");
        }

        $seen = [];
        foreach ($request->legs as $leg) {
            if ($leg->delta === 0) {
                throw new PostingRefused('A posting leg must move money.');
            }

            if ($leg->accountUuid === '' || $leg->assetCode === '') {
                throw new PostingRefused('A posting leg names an account and an asset.');
            }

            $key = "{$leg->accountUuid}|{$leg->assetCode}";
            if (isset($seen[$key])) {
                throw new PostingRefused('The source and destination must be different accounts or assets.');
            }
            $seen[$key] = true;
        }
    }

    private function assertAccountsOpen(PostingRequest $request): void
    {
        foreach ($request->legs as $leg) {
            /** @var Account|null $account */
            $account = Account::query()->withoutGlobalScope('team')->where('uuid', $leg->accountUuid)->first();

            if ($account === null) {
                throw new PostingRefused("Account not found: {$leg->accountUuid}");
            }

            // A frozen account cannot pay out. A deposit (money already
            // received, such as a card payment) and an align leg (what the row
            // already holds) are still booked.
            if ($account->frozen && ! in_array($request->kind, ['deposit', 'align'], true)) {
                throw new PostingRefused("Account {$leg->accountUuid} is frozen.");
            }
        }
    }

    /**
     * The stream events and the balance rows must commit together.
     */
    private function assertOneConnection(Connection $connection): void
    {
        $events = (new Transaction())->getConnection();

        if ($events->getName() !== $connection->getName()) {
            throw new LogicException('The account stream and account_balances must use one database connection.');
        }
    }

    private function recordLimitHit(string $accountUuid): void
    {
        try {
            AssetTransactionAggregate::retrieve($accountUuid)->limitHit()->persist();
        } catch (Throwable $e) {
            Log::warning('Could not record AccountLimitHit after a refused posting', [
                'account_uuid' => $accountUuid,
                'error'        => $e->getMessage(),
            ]);
        }
    }
}
