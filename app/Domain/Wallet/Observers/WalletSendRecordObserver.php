<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Observers;

use App\Domain\MobilePayment\Enums\ActivityItemType;
use App\Domain\MobilePayment\Models\ActivityFeedItem;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Conversion\ConversionActivity;
use App\Domain\Wallet\Services\EvmTransactionProcessor;
use App\Domain\Wallet\Services\WalletPushNotifications;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Projects the WalletSendRecord lifecycle into the activity_feed_items read
 * model so outbound sends are visible in GET /api/v1/wallet/transactions while
 * they are still pending — and after they fail — not only once confirmed
 * on-chain.
 *
 * Before this observer, an outbound send only reached the feed when the Helius
 * confirmation webhook fired (always as `confirmed`); pending and failed sends
 * were invisible to the user. Inbound transfers are projected separately by
 * {@see \App\Domain\Wallet\Services\HeliusTransactionProcessor}.
 *
 * The activity feed is a non-critical read model: a projection failure must
 * never roll back or break an actual wallet send, so the write is best-effort
 * and logged on failure. Correctness is covered by WalletSendRecordObserverTest.
 */
class WalletSendRecordObserver
{
    public function __construct(private readonly WalletPushNotifications $pushes)
    {
    }

    public function created(WalletSendRecord $record): void
    {
        $this->project($record);
    }

    public function updated(WalletSendRecord $record): void
    {
        // Only re-project on the fields the feed actually reflects — avoids a
        // redundant write when an unrelated column changes.
        if (! $record->wasChanged(['status', 'tx_hash'])) {
            return;
        }

        if (
            $record->wasChanged('status')
            && $record->status === WalletSendRecord::STATUS_FAILED
            && $record->getOriginal('status') === WalletSendRecord::STATUS_SUBMITTED
        ) {
            $this->pushes->sendFailed($record);
        }

        $this->project($record);
    }

    private function project(WalletSendRecord $record): void
    {
        // A token conversion is one "Converted" row, not a send to oneself.
        if (ConversionActivity::isConversion($record)) {
            try {
                ConversionActivity::project($record);
            } catch (Throwable $e) {
                Log::warning('WalletSendRecordObserver: conversion projection failed', ['public_id' => $record->public_id, 'error' => $e->getMessage()]);
            }

            return;
        }

        try {
            ActivityFeedItem::updateOrCreate(
                [
                    'reference_type' => WalletSendRecord::class,
                    'reference_id'   => $record->id,
                ],
                [
                    'user_id'       => $record->user_id,
                    'activity_type' => ActivityItemType::TRANSFER_OUT,
                    'amount'        => '-' . $record->amount,
                    'asset'         => $record->asset,
                    'network'       => $record->network,
                    'status'        => $record->status,
                    'protected'     => false,
                    'from_address'  => $record->sender_address,
                    'to_address'    => $record->recipient_address,
                    // Pinned to creation time so a status update never reorders
                    // the item in the cursor-paginated feed.
                    'occurred_at' => $record->created_at ?? now(),
                    'metadata'    => [
                        'intent_id' => $record->public_id,
                        'tx_hash'   => $record->tx_hash,
                    ],
                ],
            );

            $this->absorbMirroredRow($record);
        } catch (Throwable $e) {
            Log::warning('WalletSendRecordObserver: activity feed projection failed', [
                'record_id' => $record->id,
                'public_id' => $record->public_id,
                'status'    => $record->status,
                'error'     => $e->getMessage(),
            ]);
        }
    }

    /**
     * An EVM send learns its bundle tx hash only when it is confirmed, so the
     * Alchemy webhook for the same transfer can arrive first. It then finds no
     * send with that hash and mirrors the transfer as its own `evm_tx` row,
     * and the user sees the send twice. Once the send has its hash, its own
     * row is the one that stays. Only this user's mirrored row is removed: the
     * recipient's incoming row is theirs.
     */
    private function absorbMirroredRow(WalletSendRecord $record): void
    {
        $hash = (string) $record->tx_hash;
        if ($hash === '' || ! str_starts_with($hash, '0x')) {
            return;
        }

        ActivityFeedItem::query()
            ->where('user_id', $record->user_id)
            ->where('reference_type', 'evm_tx')
            ->where('reference_id', EvmTransactionProcessor::txHashToReferenceId((string) $record->network, $hash))
            ->delete();
    }
}
