<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\Wallet\Models\WalletSendRecord;

/**
 * Lets only one wallet send carry Zelta's fee for a card top-up (pricing
 * phase 2). The send claims the top-up right before it is broadcast; a
 * second send for the same top-up is refused while the first has not
 * failed, so a retried or repeated send can never pay the fee twice.
 */
final class TopUpFeeClaims
{
    /**
     * Claims the top-up named in the send's metadata for this send. True
     * when the send carries no fee, already holds the claim, or took it
     * (also from an earlier send that failed); false when another live send
     * holds it.
     */
    public function claim(WalletSendRecord $send): bool
    {
        $metadata = is_array($send->metadata) ? $send->metadata : [];
        $topupId = $metadata['card_topup_id'] ?? null;
        if (! isset($metadata['zelta_fee_atomic']) || ! is_string($topupId) || $topupId === '') {
            return true;
        }

        $sendId = (string) $send->public_id;

        // Conditional writes: two submits at once cannot both take it.
        $taken = CardTopUp::query()->whereKey($topupId)
            ->where(static function ($query) use ($sendId): void {
                $query->whereNull('zelta_fee_send_id')->orWhere('zelta_fee_send_id', $sendId);
            })
            ->update(['zelta_fee_send_id' => $sendId, 'updated_at' => now()]);
        if ($taken === 1) {
            return true;
        }

        $holder = CardTopUp::query()->whereKey($topupId)->value('zelta_fee_send_id');
        if (! is_string($holder) || self::isLive($holder)) {
            return false;
        }

        return CardTopUp::query()->whereKey($topupId)
            ->where('zelta_fee_send_id', $holder)
            ->update(['zelta_fee_send_id' => $sendId, 'updated_at' => now()]) === 1;
    }

    /**
     * Gives the claim back when the send was refused before it went out
     * (no money moved), so the person can send again.
     */
    public function release(WalletSendRecord $send): void
    {
        $topupId = is_array($send->metadata) ? ($send->metadata['card_topup_id'] ?? null) : null;
        if (! is_string($topupId) || $topupId === '') {
            return;
        }

        CardTopUp::query()->whereKey($topupId)
            ->where('zelta_fee_send_id', (string) $send->public_id)
            ->update(['zelta_fee_send_id' => null, 'updated_at' => now()]);
    }

    /**
     * True while a send that carries this top-up's fee is on its way or
     * has landed.
     */
    public static function hasLiveSend(CardTopUp $topup): bool
    {
        $holder = $topup->zelta_fee_send_id;

        return is_string($holder) && $holder !== '' && self::isLive($holder);
    }

    private static function isLive(string $sendId): bool
    {
        return WalletSendRecord::query()
            ->where('public_id', $sendId)
            ->where('status', '!=', WalletSendRecord::STATUS_FAILED)
            ->exists();
    }
}
