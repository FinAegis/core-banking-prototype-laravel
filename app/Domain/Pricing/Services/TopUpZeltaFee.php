<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\CardIssuance\Providers\Lepo\LepoCardFees;
use App\Domain\Pricing\ValueObjects\TopUpFeeDecision;
use App\Domain\Subscription\Projections\SubscriptionProjection;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Models\User;

/**
 * Decides Zelta's part of a card top-up, once, in whole cents (pricing
 * phase 2). The estimate and the start of a top-up call it with the same
 * inputs; the start stores the answer on the top-up row, and the send quote
 * and the prepared operation read it from there, so all four carry the
 * same number.
 *
 * Free plan: the card price less the card partner's issuance fee on the
 * first top-up of a card, plus zelta_topup_percent of the amount, rounded
 * half up to the cent. Pro: no fee; Zelta owes the gap between the card
 * partner's percent and Pro's percent on the part below the monthly line,
 * which is recorded only. All arithmetic is bcmath.
 */
final class TopUpZeltaFee
{
    /** Networks where the fee can travel in the same signed operation. */
    private const EVM_NETWORKS = ['polygon', 'base', 'arbitrum', 'ethereum'];

    public function __construct(
        private readonly SubscriptionProjection $subscriptions,
        private readonly TopUpFeeSwitch $switch,
    ) {
    }

    /**
     * @param  string  $amount  USDC, decimal string
     * @param  bool  $charges  TopUpFeeSwitch::charges() for this request
     * @param  string  $network  the deposit network; the fee is sent only on EVM networks
     */
    public function decide(Card $card, string $amount, bool $charges, string $network = 'polygon'): TopUpFeeDecision
    {
        if (! in_array(strtolower($network), self::EVM_NETWORKS, true)) {
            return TopUpFeeDecision::none();
        }

        $amount = self::decimal($amount);
        $user = $card->user;

        if ($user instanceof User && $this->subscriptions->for($user)['tier'] === 'pro') {
            return TopUpFeeDecision::none(
                (bool) config('pricing.topup_fees.enabled', false) ? $this->proOwesCents($card, $amount) : 0,
            );
        }

        $wallet = $this->switch->feeWallet();
        if (! $charges || $wallet === null) {
            return TopUpFeeDecision::none();
        }

        $percent = self::decimal((string) config('pricing.price_list.free.zelta_topup_percent', '0'));
        $topupCents = self::centsHalfUp(bcmul($amount, $percent, 8));
        $cardPriceCents = $this->cardPriceDue($card) ? self::cardPriceCents() : 0;

        return new TopUpFeeDecision(
            feeCents: $cardPriceCents + $topupCents,
            cardPriceCents: $cardPriceCents,
            owesCents: 0,
            feeWallet: $wallet,
            topupPercent: self::percentString($percent),
        );
    }

    /**
     * Zelta's part of the card fees for the onboarding answer (card_fees):
     * the card price Zelta keeps and Zelta's top-up percent for this user
     * and this build. Zero for Pro, for a build that cannot show the fee and
     * while the switch is off. Never negative.
     *
     * @return array{zelta_card_price_cents: int, zelta_topup_fee_percent: string}
     */
    public function describeFor(User $user, bool $charges): array
    {
        if (! $charges || $this->switch->feeWallet() === null || $this->subscriptions->for($user)['tier'] === 'pro') {
            return ['zelta_card_price_cents' => 0, 'zelta_topup_fee_percent' => '0'];
        }

        return [
            'zelta_card_price_cents'  => self::cardPriceCents(),
            'zelta_topup_fee_percent' => self::percentString(self::decimal((string) config('pricing.price_list.free.zelta_topup_percent', '0'))),
        ];
    }

    /**
     * The card price Zelta keeps on the first top-up: the free plan's card
     * price less the card partner's issuance fee, never below zero.
     */
    public static function cardPriceCents(): int
    {
        $price = (int) bcmul(self::decimal((string) config('pricing.price_list.free.card_price', '0')), '100', 0);

        return max(0, $price - LepoCardFees::issuanceFeeCents());
    }

    /**
     * The card price is due once per card: while the card is not open at the
     * provider and no send has carried the card price for one of its
     * top-ups. A send counts once it went out (submitted or confirmed),
     * even if the top-up was cancelled or expired before the deposit was
     * seen; a top-up whose fee never went out did not take it.
     */
    private function cardPriceDue(Card $card): bool
    {
        if ($card->isOpenAtProvider()) {
            return false;
        }

        return ! CardTopUp::query()
            ->where('card_id', $card->id)
            ->where('zelta_card_price_cents', '>', 0)
            ->whereIn('zelta_fee_send_id', WalletSendRecord::query()
                ->select('public_id')
                ->whereIn('status', [WalletSendRecord::STATUS_SUBMITTED, WalletSendRecord::STATUS_CONFIRMED]))
            ->exists();
    }

    /**
     * What Zelta owes a Pro person on this top-up: the card partner's
     * percent less Pro's percent on the part below the monthly line, and
     * less the percent above the line on the rest; never below zero.
     * Counted towards the line: this person's top-ups created this calendar
     * month (UTC) that were not cancelled, expired or failed.
     *
     * @param  numeric-string  $amount
     */
    private function proOwesCents(Card $card, string $amount): int
    {
        $partner = bcmul(LepoCardFees::topUpFeeFraction(), '100', 8);
        $proPercent = self::decimal((string) config('pricing.price_list.pro.topup_fee_percent', '0'));
        $capRaw = config('pricing.price_list.pro.topup_fee_cap_monthly');
        $aboveRaw = config('pricing.price_list.pro.topup_fee_percent_above_cap');

        $below = $amount;
        $above = '0';
        if (is_numeric($capRaw)) {
            $counted = self::decimal((string) CardTopUp::query()
                ->where('user_id', $card->user_id)
                ->where('created_at', '>=', now()->utc()->startOfMonth())
                ->whereNotIn('status', [CardTopUp::STATUS_CANCELLED, CardTopUp::STATUS_EXPIRED, CardTopUp::STATUS_FAILED])
                ->sum('amount'));
            $room = bcsub(self::decimal((string) $capRaw), $counted, 6);
            $room = bccomp($room, '0', 6) === 1 ? $room : '0';
            $below = bccomp($amount, $room, 6) === 1 ? $room : $amount;
            $above = bcsub($amount, $below, 6);
        }

        $abovePercent = is_numeric($aboveRaw) ? self::decimal((string) $aboveRaw) : $proPercent;

        $owes = bcadd(
            bcmul($below, self::positive(bcsub($partner, $proPercent, 8)), 8),
            bcmul($above, self::positive(bcsub($partner, $abovePercent, 8)), 8),
            8,
        );

        return self::centsHalfUp($owes);
    }

    /**
     * Dollars times percent equals cents: 100.00 USD at 0.5 % is 50 cents.
     * Rounded half up (the value is never negative).
     *
     * @param  numeric-string  $centsExact
     */
    private static function centsHalfUp(string $centsExact): int
    {
        return (int) bcadd($centsExact, '0.5', 0);
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    private static function positive(string $value): string
    {
        return bccomp($value, '0', 8) === 1 ? $value : '0';
    }

    /**
     * A percent string the app accepts (^\d{1,3}(\.\d{1,4})?$): "0.5", "0".
     *
     * @param  numeric-string  $percent
     */
    private static function percentString(string $percent): string
    {
        $value = rtrim(rtrim(bcadd($percent, '0', 4), '0'), '.');

        return $value === '' ? '0' : $value;
    }

    /**
     * @return numeric-string
     */
    private static function decimal(string $value): string
    {
        $value = trim($value);

        return is_numeric($value) && bccomp($value, '0', 8) >= 0 ? bcadd($value, '0', 8) : '0';
    }
}
