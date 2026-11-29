<?php

namespace App\Domain\Account\Aggregates;

use App\Domain\Account\DataObjects\Hash;
use App\Domain\Account\Events\AccountLimitHit;
use App\Domain\Account\Events\AssetBalanceAdded;
use App\Domain\Account\Events\AssetBalanceAligned;
use App\Domain\Account\Events\AssetBalanceSubtracted;
use App\Domain\Account\Events\MoneyAdded;
use App\Domain\Account\Events\MoneySubtracted;
use App\Domain\Account\Events\TransactionThresholdReached;
use App\Domain\Account\Exceptions\InvalidHashException;
use App\Domain\Account\Exceptions\NotEnoughFunds;
use App\Domain\Account\Repositories\NoSnapshotRepository;
use App\Domain\Account\Repositories\TransactionRepository;
use App\Domain\Account\Utils\ValidatesHash;
use Illuminate\Support\LazyCollection;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;
use Spatie\EventSourcing\StoredEvents\StoredEvent;

/**
 * The account's balances, one per asset, as its event stream records them.
 *
 * This aggregate is the truth for a custodial balance; account_balances is its
 * projection. Change a balance only through LedgerPostingService, which
 * records these events, the projection and the history in one transaction.
 */
class AssetTransactionAggregate extends AggregateRoot
{
    use ValidatesHash;

    protected const int ACCOUNT_LIMIT = 0;

    public const int COUNT_THRESHOLD = 1000;

    /**
     * @var array<string, int>
     */
    protected array $balances = [];

    public int $count = 0;

    /**
     * @throws \Illuminate\Contracts\Container\BindingResolutionException
     */
    protected function getStoredEventRepository(): TransactionRepository
    {
        return app()->make(
            abstract: TransactionRepository::class
        );
    }

    /**
     * @throws \Illuminate\Contracts\Container\BindingResolutionException
     */
    /**
     * No snapshots: the stream is always rebuilt from its events (see
     * NoSnapshotRepository for why a shared snapshot zeroed the balances).
     */
    protected function getSnapshotRepository(): NoSnapshotRepository
    {
        return new NoSnapshotRepository();
    }

    /**
     * @param  array<string, mixed>  $metadata  stored on the event, for example the posting reference
     * @return $this
     */
    public function credit(string $assetCode, int $amount, array $metadata = []): static
    {
        $this->recordThat(
            domainEvent: new AssetBalanceAdded(
                assetCode: $assetCode,
                amount: $amount,
                hash: $this->generateHashForAsset($assetCode, $amount),
                metadata: $metadata,
            )
        );

        // Recorded here, not while applying, so a rebuild of the stream never
        // records a new event of its own.
        if ($this->count >= self::COUNT_THRESHOLD) {
            $this->recordThat(new TransactionThresholdReached());
        }

        return $this;
    }

    public function applyTransactionThresholdReached(TransactionThresholdReached $event): void
    {
        $this->count = 0;
    }

    /**
     * @return $this
     */
    public function applyAssetBalanceAdded(AssetBalanceAdded $event): static
    {
        $this->validateHashForAsset(
            hash: $event->hash,
            assetCode: $event->assetCode,
            amount: $event->amount
        );

        if (! isset($this->balances[$event->assetCode])) {
            $this->balances[$event->assetCode] = 0;
        }

        $this->balances[$event->assetCode] += $event->amount;
        $this->count++;

        $this->storeHash($event->hash);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $metadata  stored on the event, for example the posting reference
     * @return $this
     */
    public function debit(string $assetCode, int $amount, array $metadata = []): static
    {
        if (! $this->hasSufficientFundsToSubtractAmount($assetCode, $amount)) {
            $this->recordThat(
                new AccountLimitHit()
            );

            $this->persist();

            throw new NotEnoughFunds("Insufficient balance for asset: {$assetCode}");
        }

        $this->recordThat(
            new AssetBalanceSubtracted(
                assetCode: $assetCode,
                amount: $amount,
                hash: $this->generateHashForAsset($assetCode, $amount),
                metadata: $metadata,
            )
        );

        return $this;
    }

    /**
     * @return $this
     */
    public function applyAssetBalanceSubtracted(AssetBalanceSubtracted $event): static
    {
        $this->validateHashForAsset(
            hash: $event->hash,
            assetCode: $event->assetCode,
            amount: $event->amount
        );

        if (! isset($this->balances[$event->assetCode])) {
            $this->balances[$event->assetCode] = 0;
        }

        $this->balances[$event->assetCode] -= $event->amount;

        $this->storeHash($event->hash);

        return $this;
    }

    /**
     * Bring the stream in line with a balance that was recorded outside it
     * (ledger:align-balances). The row already holds the money, so the
     * projector does not apply this event.
     *
     * @param  array<string, mixed>  $metadata
     * @return $this
     */
    public function align(string $assetCode, int $delta, array $metadata = []): static
    {
        $this->recordThat(new AssetBalanceAligned(assetCode: $assetCode, delta: $delta, metadata: $metadata));

        return $this;
    }

    public function applyAssetBalanceAligned(AssetBalanceAligned $event): void
    {
        $this->balances[$event->assetCode] = ($this->balances[$event->assetCode] ?? 0) + $event->delta;
    }

    /**
     * The legacy USD TransactionAggregate writes MoneyAdded and MoneySubtracted
     * to the same stream. They are USD, so the stream keeps one USD balance.
     */
    public function applyMoneyAdded(MoneyAdded $event): void
    {
        $this->balances['USD'] = ($this->balances['USD'] ?? 0) + $event->money->getAmount();
    }

    public function applyMoneySubtracted(MoneySubtracted $event): void
    {
        $this->balances['USD'] = ($this->balances['USD'] ?? 0) - $event->money->getAmount();
    }

    /**
     * Record that a debit was refused for lack of funds, as debit() does.
     *
     * @return $this
     */
    public function limitHit(): static
    {
        $this->recordThat(new AccountLimitHit());

        return $this;
    }

    /**
     * Store the recorded events without running their handlers, for
     * LedgerPostingService, which projects them in its own transaction and
     * runs the handlers after the commit. Throws CouldNotPersistAggregate when
     * another writer moved the stream since it was retrieved.
     *
     * @return LazyCollection<int, StoredEvent>
     */
    public function persistForPosting(): LazyCollection
    {
        $storedEvents = $this->persistWithoutApplyingToEventHandlers();
        $this->aggregateVersionAfterReconstitution = $this->aggregateVersion;

        return $storedEvents;
    }

    protected function hasSufficientFundsToSubtractAmount(string $assetCode, int $amount): bool
    {
        $balance = $this->balances[$assetCode] ?? 0;

        return $balance - $amount >= self::ACCOUNT_LIMIT;
    }

    /**
     * The number of events in the stream, for references that must change
     * whenever the stream does (ledger:align-balances).
     */
    public function streamVersion(): int
    {
        return $this->aggregateVersion;
    }

    public function getBalance(string $assetCode): int
    {
        return $this->balances[$assetCode] ?? 0;
    }

    /**
     * @return array<string, int>
     */
    public function getAllBalances(): array
    {
        return $this->balances;
    }

    /**
     * Generate hash for asset transaction.
     */
    protected function generateHashForAsset(string $assetCode, int $amount): Hash
    {
        $data = sprintf('%s:%d:%d', $assetCode, $amount, time());

        return new Hash(hash('sha3-512', $data));
    }

    /**
     * Validate hash for asset transaction.
     *
     * @throws InvalidHashException
     */
    protected function validateHashForAsset(Hash $hash, string $assetCode, int $amount): void
    {
        // For now, just validate that the hash exists and is in correct format
        // In production, you would implement proper hash validation logic
        if (! $hash->getHash() || strlen($hash->getHash()) !== 128) {
            throw new InvalidHashException('Invalid hash format');
        }
    }
}
