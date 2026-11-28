<?php

declare(strict_types=1);

namespace App\Domain\Account\Services;

use App\Domain\Account\Exceptions\NotEnoughFunds;
use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\Shared\Contracts\AccountOperationsInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Adapter implementing AccountOperationsInterface for domain decoupling.
 *
 * This adapter bridges the shared interface with the concrete Account domain
 * implementation, enabling other domains to depend on the abstraction. Every
 * balance change goes through LedgerPostingService (the account stream is the
 * truth), never straight to the aggregate or the balance row.
 */
class AccountOperationsAdapter implements AccountOperationsInterface
{
    /**
     * In-memory storage for balance locks (would use Redis/DB in production).
     *
     * @var array<string, array{account_id: string, asset_code: string, amount: string}>
     */
    private array $locks = [];

    public function __construct(
        private readonly LedgerPostingService $ledger,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function getBalance(string $accountId, string $assetCode): string
    {
        $account = Account::where('uuid', $accountId)->first();

        if (! $account) {
            return '0';
        }

        return (string) $account->getBalance($assetCode);
    }

    /**
     * {@inheritDoc}
     */
    public function hasSufficientBalance(string $accountId, string $assetCode, string $amount): bool
    {
        $account = Account::where('uuid', $accountId)->first();

        if (! $account) {
            return false;
        }

        return $account->hasSufficientBalance($assetCode, (int) $amount);
    }

    /**
     * {@inheritDoc}
     */
    public function credit(
        string $accountId,
        string $assetCode,
        string $amount,
        string $reference,
        array $metadata = []
    ): string {
        return $this->post('deposit', [
            new PostingLeg($accountId, $assetCode, $this->minorUnits($amount), 'deposit', $reference !== '' ? $reference : "Credit {$assetCode}"),
        ], $reference, $metadata);
    }

    /**
     * {@inheritDoc}
     */
    public function debit(
        string $accountId,
        string $assetCode,
        string $amount,
        string $reference,
        array $metadata = []
    ): string {
        return $this->post('withdrawal', [
            new PostingLeg($accountId, $assetCode, -$this->minorUnits($amount), 'withdrawal', $reference !== '' ? $reference : "Debit {$assetCode}"),
        ], $reference, $metadata);
    }

    /**
     * {@inheritDoc}
     */
    public function transfer(
        string $fromAccountId,
        string $toAccountId,
        string $assetCode,
        string $amount,
        string $reference,
        array $metadata = []
    ): string {
        $minor = $this->minorUnits($amount);

        // One posting: the debit and the credit commit together.
        return $this->post('transfer', [
            new PostingLeg($fromAccountId, $assetCode, -$minor, 'transfer_out', 'Transfer to ' . substr($toAccountId, 0, 8), $toAccountId),
            new PostingLeg($toAccountId, $assetCode, $minor, 'transfer_in', 'Transfer from ' . substr($fromAccountId, 0, 8), $fromAccountId),
        ], $reference, $metadata);
    }

    /**
     * Book through LedgerPostingService. The interface does not promise
     * idempotency (a caller's reference may repeat), so every call is its own
     * posting; the caller's reference is kept in the metadata.
     *
     * @param  list<PostingLeg>  $legs
     * @param  array<string, mixed>  $metadata
     *
     * @throws NotEnoughFunds
     */
    private function post(string $kind, array $legs, string $reference, array $metadata): string
    {
        $transactionId = (string) Str::uuid();

        try {
            $this->ledger->post(new PostingRequest(
                reference: "account_ops:{$transactionId}",
                kind: $kind,
                legs: $legs,
                metadata: ['client_reference' => $reference] + $metadata,
            ));
        } catch (InsufficientFunds $short) {
            throw new NotEnoughFunds("Insufficient {$short->assetCode} balance for {$kind}", 0, $short);
        }

        return $transactionId;
    }

    /**
     * Amounts arrive as strings of whole minor units.
     */
    private function minorUnits(string $amount): int
    {
        if (preg_match('/^\d+$/', $amount) !== 1 || (int) $amount <= 0) {
            throw new InvalidArgumentException('The amount must be a positive whole number of minor units.');
        }

        return (int) $amount;
    }

    /**
     * {@inheritDoc}
     */
    public function lockBalance(
        string $accountId,
        string $assetCode,
        string $amount,
        string $reason
    ): string {
        $account = Account::where('uuid', $accountId)->firstOrFail();

        if (! $account->hasSufficientBalance($assetCode, (int) $amount)) {
            throw new NotEnoughFunds(
                "Insufficient {$assetCode} balance for lock"
            );
        }

        $lockId = 'lock_' . Str::uuid();

        // Store lock information
        $this->locks[$lockId] = [
            'account_id' => $accountId,
            'asset_code' => $assetCode,
            'amount'     => $amount,
            'reason'     => $reason,
            'created_at' => now()->toIso8601String(),
        ];

        // Debit the amount to "lock" it
        $this->debit($accountId, $assetCode, $amount, "Lock: {$reason}");

        return $lockId;
    }

    /**
     * {@inheritDoc}
     */
    public function unlockBalance(string $lockId): bool
    {
        if (! isset($this->locks[$lockId])) {
            return false;
        }

        $lock = $this->locks[$lockId];

        // Credit back the locked amount
        $this->credit(
            $lock['account_id'],
            $lock['asset_code'],
            $lock['amount'],
            "Unlock: {$lockId}"
        );

        unset($this->locks[$lockId]);

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function getAccount(string $accountId): ?array
    {
        $account = Account::where('uuid', $accountId)->first();

        if (! $account) {
            return null;
        }

        return [
            'id'         => (string) $account->id,
            'uuid'       => $account->uuid,
            'user_id'    => (string) $account->user_id,
            'type'       => $account->type ?? 'standard',
            'status'     => $account->status ?? 'active',
            'created_at' => $account->created_at?->toIso8601String() ?? '',
        ];
    }
}
