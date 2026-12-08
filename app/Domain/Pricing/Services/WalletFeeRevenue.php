<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\Subscription\Models\RevenueEvent;
use App\Domain\Wallet\Models\WalletSendRecord;

/**
 * Records Zelta's fee income from a confirmed wallet send that carried the
 * fee (pricing phase 2): one revenue_events row for the card price and one
 * for the top-up fee, in US cents, keyed by the send. Writing it again
 * changes nothing, because the unique index covers the source, the send and
 * the kind.
 */
final class WalletFeeRevenue
{
    public const SOURCE = 'chain';

    public const TYPE_CARD_PRICE = 'card_price';

    public const TYPE_TOPUP_FEE = 'topup_fee';

    public function record(WalletSendRecord $send): void
    {
        $metadata = is_array($send->metadata) ? $send->metadata : [];
        if ($send->status !== WalletSendRecord::STATUS_CONFIRMED || ! isset($metadata['zelta_fee_atomic'], $metadata['zelta_fee_cents'])) {
            return;
        }

        $feeCents = max(0, (int) $metadata['zelta_fee_cents']);
        $cardPriceCents = min($feeCents, max(0, (int) ($metadata['zelta_card_price_cents'] ?? 0)));
        $topupCents = $feeCents - $cardPriceCents;

        foreach ([self::TYPE_CARD_PRICE => $cardPriceCents, self::TYPE_TOPUP_FEE => $topupCents] as $type => $cents) {
            if ($cents <= 0) {
                continue;
            }

            RevenueEvent::query()->updateOrCreate(
                ['source_type' => self::SOURCE, 'source_event_id' => (string) $send->public_id, 'event_type' => $type],
                [
                    'user_id'             => (int) $send->user_id,
                    'user_id_hash'        => hash_hmac('sha256', (string) $send->user_id, (string) config('app.key')),
                    'aggregate_id'        => isset($metadata['card_topup_id']) ? (string) $metadata['card_topup_id'] : null,
                    'amount'              => $cents,
                    'amount_decimals'     => 2,
                    'amount_denomination' => 'USD',
                    'payload'             => ['network' => $send->network, 'asset' => $send->asset, 'fee_wallet' => $metadata['zelta_fee_wallet'] ?? null],
                    'emitted_at'          => $send->confirmed_at ?? now(),
                ],
            );
        }
    }
}
