<?php

declare(strict_types=1);

namespace App\Domain\Account\Ledger;

use App\Domain\Account\Actions\CreditAccount;
use App\Domain\Account\Actions\DebitAccount;
use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\Events\AssetBalanceAdded;
use App\Domain\Account\Events\AssetBalanceSubtracted;
use App\Domain\Account\Ledger\Exceptions\BalanceDrift;
use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\Exceptions\PostingConflict;
use App\Domain\Account\Ledger\Exceptions\PostingRefused;
use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Models\Transaction;
use App\Domain\Account\Models\TransactionProjection;
use Closure;
use Exception;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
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

        try {
            /** @var array{0: Posting, 1: list<StoredEvent>} $booked */
            $booked = $this->transact($connection, fn (): array => $this->book($connection, $request, $fingerprint));
        } catch (InsufficientFunds $refused) {
            $this->recordLimitHit($refused->accountUuid);

            throw $refused;
        }

        [$posting, $storedEvents] = $booked;
        $this->runHandlers($posting, $storedEvents);

        return $posting;
    }

    /**
     * Bring the stream of one account and asset in line with its
     * account_balances row (ledger:align-balances). The row is locked and the
     * stream read inside the same transaction as the align event, so a
     * posting that commits meanwhile either waits or makes this one retry on
     * the fresh stream; the delta can never be taken from a stale pair.
     * Returns null when the stream already matches the row.
     */
    public function alignToRecordedBalance(string $accountUuid, string $assetCode): ?Posting
    {
        $connection = (new AccountBalance())->getConnection();
        $this->assertOneConnection($connection);

        /** @var array{0: Posting, 1: list<StoredEvent>}|null $booked */
        $booked = $this->transact($connection, function () use ($connection, $accountUuid, $assetCode): ?array {
            $aggregate = AssetTransactionAggregate::retrieve($accountUuid);
            $stream = $aggregate->getBalance($assetCode);

            $row = (int) AccountBalance::query()
                ->where('account_uuid', $accountUuid)
                ->where('asset_code', $assetCode)
                ->lockForUpdate()
                ->value('balance');

            $delta = $row - $stream;
            if ($delta === 0) {
                return null;
            }

            $request = new PostingRequest(
                reference: "align:{$accountUuid}:{$assetCode}:{$aggregate->streamVersion()}",
                kind: 'align',
                legs: [new PostingLeg($accountUuid, $assetCode, $delta, 'align', 'Aligned to the recorded balance')],
                metadata: ['stream_before' => $stream, 'row' => $row],
            );

            return $this->book($connection, $request, $request->fingerprint());
        });

        if ($booked === null) {
            return null;
        }

        [$posting, $storedEvents] = $booked;
        $this->runHandlers($posting, $storedEvents);

        return $posting;
    }

    /**
     * Bring one account and asset to a balance an outside source of truth
     * reports (a custodian sync). Like alignToRecordedBalance(), the stream is
     * read inside the posting transaction and the reference carries its
     * version, so the difference is never taken from a stale stream and two
     * syncs that saw the same stream book once. Unlike an align, this moves
     * the balance row and writes a history row: a deposit when the target is
     * higher, a withdrawal when it is lower. Returns null when the stream
     * already holds the target.
     *
     * @param  string  $referencePrefix  for example "custodian_sync"; the
     *                                   reference is "{prefix}:{account}:{asset}:{streamVersion}"
     * @param  array<string, mixed>  $metadata
     */
    public function adjustToBalance(
        string $accountUuid,
        string $assetCode,
        int $target,
        string $referencePrefix,
        string $description,
        array $metadata = [],
    ): ?Posting {
        $connection = (new AccountBalance())->getConnection();
        $this->assertOneConnection($connection);

        /** @var array{0: Posting, 1: list<StoredEvent>}|null $booked */
        $booked = $this->transact($connection, function () use ($connection, $accountUuid, $assetCode, $target, $referencePrefix, $description, $metadata): ?array {
            $aggregate = AssetTransactionAggregate::retrieve($accountUuid);
            $stream = $aggregate->getBalance($assetCode);

            $delta = $target - $stream;
            if ($delta === 0) {
                return null;
            }

            $deposit = $delta > 0;
            $request = new PostingRequest(
                reference: "{$referencePrefix}:{$accountUuid}:{$assetCode}:{$aggregate->streamVersion()}",
                kind: $deposit ? 'deposit' : 'withdrawal',
                legs: [new PostingLeg($accountUuid, $assetCode, $delta, $deposit ? 'deposit' : 'withdrawal', $description)],
                metadata: $metadata + ['stream_before' => $stream, 'target' => $target],
            );
            $this->assertWellFormed($request);

            return $this->book($connection, $request, $request->fingerprint());
        });

        if ($booked === null) {
            return null;
        }

        [$posting, $storedEvents] = $booked;
        $this->runHandlers($posting, $storedEvents);

        return $posting;
    }

    public function find(string $reference): ?Posting
    {
        /** @var LedgerPosting|null $posting */
        $posting = LedgerPosting::query()->where('reference', $reference)->first();

        return $posting === null ? null : Posting::fromModel($posting, alreadyPosted: true);
    }

    /**
     * Run one posting transaction on the balances' connection. A stale stream
     * version (another writer persisted first) is retried on the fresh
     * stream up to five times. Under MySQL REPEATABLE READ a retry inside an
     * enclosing transaction keeps that transaction's read view, so it only
     * helps when the posting is the outermost transaction (and on SQLite);
     * it is harmless otherwise. A deadlock ends an enclosing transaction too,
     * so it is retried only when the posting is the outermost transaction.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function transact(Connection $connection, Closure $work): mixed
    {
        $outermost = $connection->transactionLevel() === 0;

        $attempt = 0;
        while (true) {
            $attempt++;

            try {
                return $connection->transaction(fn (): mixed => $work());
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
    }

    /**
     * Run the stored events' handlers after the commit (the queued
     * AccountProjector, which finds its claim, and the reactors). The money
     * has moved by now, so a failing handler is logged as CRITICAL instead of
     * reporting the booked posting as failed: a caller that believed it
     * failed would book or credit it again by hand.
     *
     * @param  list<StoredEvent>  $storedEvents
     */
    private function runHandlers(Posting $posting, array $storedEvents): void
    {
        foreach ($storedEvents as $storedEvent) {
            try {
                $storedEvent->handleForAggregateRoot();
            } catch (Throwable $e) {
                Log::critical('An event handler failed after a ledger posting was booked', [
                    'reference'       => $posting->reference,
                    'posting_uuid'    => $posting->uuid,
                    'stored_event_id' => $storedEvent->id,
                    'event'           => $storedEvent->event_class,
                    'error'           => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return array{0: Posting, 1: list<StoredEvent>}
     */
    private function book(Connection $connection, PostingRequest $request, string $fingerprint): array
    {
        $uuid = $request->uuid ?? (string) Str::uuid();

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
            /** @var LedgerPosting|null $existing */
            $existing = LedgerPosting::query()->where('reference', $request->reference)->first();

            if ($existing === null) {
                throw new PostingConflict("The identifier {$uuid} belongs to another posting.");
            }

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

            try {
                if ($event instanceof AssetBalanceAdded) {
                    app(CreditAccount::class)($event);
                } elseif ($event instanceof AssetBalanceSubtracted) {
                    app(DebitAccount::class)($event);
                }
            } catch (QueryException $databaseError) {
                // Deadlocks and other database errors are retried or reported as they are.
                throw $databaseError;
            } catch (Exception $refused) {
                // The row holds less than the stream, or is missing.
                Log::critical('account_balances drifted from the account stream; posting refused', [
                    'reference'    => $request->reference,
                    'account_uuid' => $storedEvent->aggregate_uuid,
                    'error'        => $refused->getMessage(),
                ]);

                throw new BalanceDrift("The balance row of account {$storedEvent->aggregate_uuid} does not match its stream: {$refused->getMessage()}", 0, $refused);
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

        if ($request->uuid !== null && ! Str::isUuid($request->uuid)) {
            throw new PostingRefused('A posting identifier must be a UUID.');
        }

        // A conversion can have more legs: a basket is split into all its parts.
        $count = count($request->legs);
        if ($count < 1 || ($count > 2 && $request->kind !== 'conversion')) {
            throw new PostingRefused('A posting has one or two legs.');
        }

        if ($request->kind === 'transfer' && $count !== 2) {
            throw new PostingRefused('A transfer posting has two legs.');
        }

        if ($request->kind === 'conversion') {
            $accounts = array_unique(array_map(fn (PostingLeg $leg): string => $leg->accountUuid, $request->legs));
            if ($count < 2 || count($accounts) !== 1) {
                throw new PostingRefused('A conversion posting has two or more legs on one account.');
            }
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

        // A leg's sign must match the kind, so a caller's sign bug cannot turn
        // a deposit into a debit (deposits skip the frozen check).
        $signs = array_map(fn (PostingLeg $leg): int => $leg->delta <=> 0, $request->legs);
        sort($signs);
        $valid = match ($request->kind) {
            'deposit'    => ! in_array(-1, $signs, true),
            'withdrawal' => ! in_array(1, $signs, true),
            'transfer'   => $signs === [-1, 1],
            'conversion' => in_array(-1, $signs, true) && in_array(1, $signs, true),
            default      => true,
        };
        if (! $valid) {
            throw new PostingRefused("The legs of a {$request->kind} posting have the wrong signs.");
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
