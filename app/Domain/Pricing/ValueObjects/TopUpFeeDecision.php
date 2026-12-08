<?php

declare(strict_types=1);

namespace App\Domain\Pricing\ValueObjects;

/**
 * Zelta's part of one card top-up, in whole cents. feeCents is what the
 * person pays Zelta with the deposit (cardPriceCents of it is the card
 * price); owesCents is what Zelta owes a Pro person (recorded only).
 * topupPercent is the percent string shown as zelta_topup_fee_percent.
 */
final readonly class TopUpFeeDecision
{
    public function __construct(
        public int $feeCents,
        public int $cardPriceCents,
        public int $owesCents,
        public ?string $feeWallet,
        public string $topupPercent,
    ) {
    }

    public static function none(int $owesCents = 0): self
    {
        return new self(0, 0, $owesCents, null, '0');
    }
}
