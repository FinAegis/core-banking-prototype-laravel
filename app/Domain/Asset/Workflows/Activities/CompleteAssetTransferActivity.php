<?php

declare(strict_types=1);

namespace App\Domain\Asset\Workflows\Activities;

use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Asset\Aggregates\AssetTransferAggregate;
use App\Domain\Asset\Services\AssetTransferBooking;
use InvalidArgumentException;
use Workflow\Activity;

/**
 * Completes an initiated asset transfer. The money moves first, through
 * AssetTransferBooking, with the amounts the initiated record holds; only
 * then is the record completed. A retry finds the transfer booked and moves
 * nothing again.
 *
 * The parameters after the transfer id are accepted for older callers and
 * are not used: the initiated record is the source of the amounts.
 */
class CompleteAssetTransferActivity extends Activity
{
    public function execute(
        string $transferId,
        ?AccountUuid $fromAccountUuid = null,
        ?AccountUuid $toAccountUuid = null,
        ?string $fromAssetCode = null,
        ?string $toAssetCode = null,
        ?Money $fromAmount = null,
        ?Money $toAmount = null,
        ?float $exchangeRate = null
    ): bool {
        $booking = app(AssetTransferBooking::class);

        if ($booking->completeIfBooked($transferId) !== null) {
            return true;
        }

        $record = AssetTransferAggregate::retrieve($transferId);
        $from = $record->getFromAccountUuid();
        $to = $record->getToAccountUuid();

        if ($record->getStatus() !== 'initiated' || $from === null || $to === null) {
            throw new InvalidArgumentException('Transfer must be initiated before it can be completed');
        }

        $booking->book(
            transferId: $transferId,
            fromAccountUuid: (string) $from,
            toAccountUuid: (string) $to,
            fromAssetCode: (string) $record->getFromAssetCode(),
            toAssetCode: (string) $record->getToAssetCode(),
            fromAmount: (int) $record->getFromAmount()?->getAmount(),
            toAmount: (int) $record->getToAmount()?->getAmount(),
            exchangeRate: $record->getExchangeRate(),
        );

        return true;
    }
}
