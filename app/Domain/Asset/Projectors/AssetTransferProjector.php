<?php

declare(strict_types=1);

namespace App\Domain\Asset\Projectors;

use App\Domain\Asset\Events\AssetTransferCompleted;
use App\Domain\Asset\Events\AssetTransferFailed;
use App\Domain\Asset\Events\AssetTransferInitiated;
use Illuminate\Support\Facades\Log;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * Logs asset transfers and conversions. It moves no money and writes no
 * history.
 *
 * The money of a transfer moves through AssetTransferBooking (the account
 * streams and LedgerPostingService) before its "completed" event is stored,
 * so applying the event here would book it twice, and a replay would move
 * money for old events that never moved any. ledger:verify-balances lists
 * old completed events that were never applied.
 */
class AssetTransferProjector extends Projector
{
    /** The claim name the projector used while it moved money (old claims keep it). */
    public const PROJECTION = 'asset_transfer';

    public function onAssetTransferInitiated(AssetTransferInitiated $event): void
    {
        Log::info('Asset transfer initiated', [
            'from_account'  => (string) $event->fromAccountUuid,
            'to_account'    => (string) $event->toAccountUuid,
            'from_asset'    => $event->fromAssetCode,
            'to_asset'      => $event->toAssetCode,
            'from_amount'   => $event->getFromAmount(),
            'to_amount'     => $event->getToAmount(),
            'exchange_rate' => $event->exchangeRate,
        ]);
    }

    public function onAssetTransferCompleted(AssetTransferCompleted $event): void
    {
        Log::info('Asset transfer completed', [
            'transfer_id'  => $event->transferId ?? $event->aggregateRootUuid(),
            'from_account' => (string) $event->fromAccountUuid,
            'to_account'   => (string) $event->toAccountUuid,
            'from_asset'   => $event->fromAssetCode,
            'to_asset'     => $event->toAssetCode,
            'from_amount'  => $event->fromAmount->getAmount(),
            'to_amount'    => $event->toAmount->getAmount(),
        ]);
    }

    public function onAssetTransferFailed(AssetTransferFailed $event): void
    {
        Log::warning('Asset transfer failed', [
            'from_account' => (string) $event->fromAccountUuid,
            'to_account'   => (string) $event->toAccountUuid,
            'from_asset'   => $event->fromAssetCode,
            'to_asset'     => $event->toAssetCode,
            'reason'       => $event->reason,
        ]);
    }
}
