<?php

declare(strict_types=1);

namespace App\Domain\Asset\Services;

use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Asset\Aggregates\AssetTransactionAggregate;

/**
 * Books a single-account asset deposit or withdrawal: the money moves first,
 * through LedgerPostingService under the reference
 * "asset_transaction:{transactionId}", and only then is the
 * AssetTransactionAggregate record written. A retry with the same transaction
 * id moves nothing again and writes the record if it is missing.
 */
final class AssetTransactionBooking
{
    public function __construct(
        private readonly LedgerPostingService $ledger,
    ) {
    }

    public static function reference(string $transactionId): string
    {
        return "asset_transaction:{$transactionId}";
    }

    /**
     * @param  array<string, mixed>  $metadata  stored on the record
     */
    public function deposit(string $transactionId, string $accountUuid, string $assetCode, int $amount, string $description, array $metadata = []): void
    {
        $this->ledger->post(new PostingRequest(
            reference: self::reference($transactionId),
            kind: 'deposit',
            legs: [new PostingLeg($accountUuid, $assetCode, $amount, 'deposit', $description)],
            metadata: ['transaction_id' => $transactionId],
        ));

        $record = AssetTransactionAggregate::retrieve($transactionId);
        if ($record->getType() === null) {
            $record->credit(new AccountUuid($accountUuid), $assetCode, new Money($amount), $description, $metadata)->persist();
        }
    }

    /**
     * @param  array<string, mixed>  $metadata  stored on the record
     *
     * @throws InsufficientFunds when the account's stream does not hold the amount
     */
    public function withdraw(string $transactionId, string $accountUuid, string $assetCode, int $amount, string $description, array $metadata = []): void
    {
        $this->ledger->post(new PostingRequest(
            reference: self::reference($transactionId),
            kind: 'withdrawal',
            legs: [new PostingLeg($accountUuid, $assetCode, -$amount, 'withdrawal', $description)],
            metadata: ['transaction_id' => $transactionId],
        ));

        $record = AssetTransactionAggregate::retrieve($transactionId);
        if ($record->getType() === null) {
            $record->debit(new AccountUuid($accountUuid), $assetCode, new Money($amount), $description, $metadata)->persist();
        }
    }

    /**
     * A version 4 formatted UUID from a seed, the same for every attempt.
     */
    public static function idFor(string $seed): string
    {
        $hash = substr(hash('sha256', $seed), 0, 32);
        $hash[12] = '4';
        $hash[16] = dechex(0x8 | (hexdec($hash[16]) & 0x3));

        return sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12));
    }
}
