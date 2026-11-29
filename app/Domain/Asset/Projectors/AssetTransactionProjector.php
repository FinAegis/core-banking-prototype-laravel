<?php

declare(strict_types=1);

namespace App\Domain\Asset\Projectors;

use App\Domain\Asset\Events\AssetTransactionCreated;
use Illuminate\Support\Facades\Log;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * Logs single-account asset credits and debits. It moves no money and writes
 * no history.
 *
 * The money of an asset deposit or withdrawal moves through
 * AssetTransactionBooking (the account stream and LedgerPostingService)
 * before its record is stored, so applying the record here would book it
 * twice, and a replay would move money for old records that never moved any.
 * ledger:verify-balances lists old records that were never applied.
 */
class AssetTransactionProjector extends Projector
{
    /** The claim name the projector used while it moved money (old claims keep it). */
    public const PROJECTION = 'asset_transaction';

    public function onAssetTransactionCreated(AssetTransactionCreated $event): void
    {
        Log::info('Asset transaction recorded', [
            'account_uuid' => (string) $event->accountUuid,
            'asset_code'   => $event->assetCode,
            'type'         => $event->type,
            'amount'       => $event->getAmount(),
        ]);
    }
}
