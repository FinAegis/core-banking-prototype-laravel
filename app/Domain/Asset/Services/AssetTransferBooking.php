<?php

declare(strict_types=1);

namespace App\Domain\Asset\Services;

use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\Exceptions\PostingConflict;
use App\Domain\Account\Ledger\Exceptions\PostingRefused;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Asset\Aggregates\AssetTransferAggregate;
use LogicException;

/**
 * Books an asset transfer or conversion: the money moves first, through
 * LedgerPostingService under the reference "asset_transfer:{transferId}",
 * and only then is the AssetTransferAggregate record completed. A stored
 * "completed" transfer therefore always has its money moved.
 *
 * The record is completed from the posting, not from the caller's figures, so
 * a retry that would now compute a different amount (a changed exchange rate)
 * still records what was booked. For the same reason book() returns the
 * already-booked transfer when the transfer id was booked before, whatever
 * amounts the caller passes now: the transfer id is the idempotency key, so
 * callers must derive it from the operation (the batch item, the workflow
 * step), never reuse one id for a different transfer.
 */
final class AssetTransferBooking
{
    public function __construct(
        private readonly LedgerPostingService $ledger,
    ) {
    }

    public static function reference(string $transferId): string
    {
        return "asset_transfer:{$transferId}";
    }

    /**
     * Move the money once and complete the record.
     *
     * @param  array<string, mixed>  $metadata  stored on the transfer record
     *
     * @throws InsufficientFunds when the source stream does not hold the amount
     * @throws PostingRefused when an account is missing or frozen, or the legs are invalid
     * @throws PostingConflict when the transfer id was booked with other amounts
     */
    public function book(
        string $transferId,
        string $fromAccountUuid,
        string $toAccountUuid,
        string $fromAssetCode,
        string $toAssetCode,
        int $fromAmount,
        int $toAmount,
        ?float $exchangeRate = null,
        ?string $description = null,
        array $metadata = [],
    ): AssetTransferAggregate {
        $existing = $this->completeIfBooked($transferId);
        if ($existing !== null) {
            return $existing;
        }

        $sameAccount = $fromAccountUuid === $toAccountUuid;
        $subtype = $fromAssetCode !== $toAssetCode ? 'conversion' : null;

        $this->ledger->post(new PostingRequest(
            reference: self::reference($transferId),
            kind: $sameAccount ? 'conversion' : 'transfer',
            legs: [
                new PostingLeg(
                    $fromAccountUuid,
                    $fromAssetCode,
                    -$fromAmount,
                    'transfer_out',
                    $sameAccount ? "Converted {$fromAssetCode} to {$toAssetCode}" : 'Transfer to ' . substr($toAccountUuid, 0, 8),
                    $sameAccount ? null : $toAccountUuid,
                    $subtype,
                ),
                new PostingLeg(
                    $toAccountUuid,
                    $toAssetCode,
                    $toAmount,
                    'transfer_in',
                    $sameAccount ? "Converted from {$fromAssetCode}" : 'Transfer from ' . substr($fromAccountUuid, 0, 8),
                    $sameAccount ? null : $fromAccountUuid,
                    $subtype,
                ),
            ],
            metadata: [
                'transfer_id'     => $transferId,
                'exchange_rate'   => $exchangeRate,
                'description'     => $description,
                'record_metadata' => $metadata,
            ],
        ));

        return $this->completeIfBooked($transferId)
            ?? throw new LogicException("The posting for asset transfer {$transferId} is missing after it was booked.");
    }

    /**
     * When the transfer's money has moved, complete its record if that is
     * still missing and return it; null when nothing was booked yet.
     */
    public function completeIfBooked(string $transferId): ?AssetTransferAggregate
    {
        /** @var LedgerPosting|null $posting */
        $posting = LedgerPosting::query()->where('reference', self::reference($transferId))->first();
        if ($posting === null) {
            return null;
        }

        $record = AssetTransferAggregate::retrieve($transferId);
        $status = $record->getStatus();

        if ($status === 'completed') {
            return $record;
        }

        if ($status === 'failed') {
            throw new LogicException("Asset transfer {$transferId} is recorded as failed, but its money moved (posting {$posting->uuid}).");
        }

        if ($status === null) {
            [$out, $in] = $this->legs($posting);
            /** @var array<string, mixed> $meta */
            $meta = $posting->metadata ?? [];
            $rate = $meta['exchange_rate'] ?? null;
            $description = $meta['description'] ?? null;
            $recordMetadata = $meta['record_metadata'] ?? null;

            $record->initiate(
                fromAccountUuid: new AccountUuid((string) $out['account_uuid']),
                toAccountUuid: new AccountUuid((string) $in['account_uuid']),
                fromAssetCode: (string) $out['asset_code'],
                toAssetCode: (string) $in['asset_code'],
                fromAmount: new Money(-(int) $out['delta']),
                toAmount: new Money((int) $in['delta']),
                exchangeRate: is_numeric($rate) ? (float) $rate : null,
                description: is_string($description) ? $description : null,
                metadata: is_array($recordMetadata) && $recordMetadata !== [] ? $recordMetadata : null,
            );
        }

        $record->complete($transferId)->persist();

        return $record;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} the debit leg and the credit leg
     */
    private function legs(LedgerPosting $posting): array
    {
        $out = null;
        $in = null;
        foreach ($posting->legs as $leg) {
            if ((int) $leg['delta'] < 0) {
                $out = $leg;
            } else {
                $in = $leg;
            }
        }

        if ($out === null || $in === null) {
            throw new LogicException("Posting {$posting->reference} is not a two-leg transfer.");
        }

        return [$out, $in];
    }
}
