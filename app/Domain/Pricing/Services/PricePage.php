<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * What the Zelta Terms and the public price page (zelta.app/prices) say about
 * Zelta's prices. The words come from the same PriceList the app and the fee
 * code read, so the pages always match what the server charges.
 *
 * Both go live on the notice day (PriceList::noticeIsPublished()) and only on
 * the Zelta site: the FinAegis demo site never shows them.
 */
final class PricePage
{
    public function __construct(private readonly PriceList $priceList)
    {
    }

    /**
     * A price setting that the price list refuses (for example "9,00") keeps
     * the live Terms and hides the price page, instead of breaking the Terms.
     */
    public function isPublished(): bool
    {
        if (self::isFinAegisSite() || ! $this->priceList->noticeIsPublished()) {
            return false;
        }

        try {
            $this->priceList->current();
        } catch (InvalidArgumentException $e) {
            Log::warning('Price notice hidden: a price setting is invalid.', ['error' => $e->getMessage()]);

            return false;
        }

        return true;
    }

    public static function isFinAegisSite(): bool
    {
        return app()->environment('demo') || (bool) config('brand.show_promo_pages');
    }

    /** The notice day as the pages write it, for example "December 16, 2026". */
    public function noticeDate(): string
    {
        return $this->priceList->noticeAt()?->format('F j, Y') ?? '';
    }

    /** The start day as the pages write it, for example "January 15, 2027". */
    public function startDate(): string
    {
        return $this->priceList->startsAt()?->format('F j, Y') ?? '';
    }

    /**
     * @return array{
     *     card_price: string,
     *     card_price_words: string,
     *     card_monthly_fee: string,
     *     topup_percent: string,
     *     partner_percent: string,
     *     zelta_percent: string,
     *     pro_card_is_free: bool,
     *     pro_card_price: string,
     *     pro_monthly_is_free: bool,
     *     pro_card_monthly_fee: string,
     *     pro_topup: string
     * }
     */
    public function prices(): array
    {
        $list = $this->priceList->current();
        $free = $list['free'];
        $pro = $list['pro'];

        $freeTopup = (string) $free['topup_fee_percent'];
        $partner = (string) $free['topup_partner_percent'];
        /** @var numeric-string $freeTopup */
        /** @var numeric-string $partner */
        $zelta = bcsub($freeTopup, $partner, 2);

        $proTopup = self::percent((string) $pro['topup_fee_percent']);
        $proTopupText = $pro['topup_fee_cap_monthly'] !== null && $pro['topup_fee_percent_above_cap'] !== null
            ? sprintf(
                '%s on the first %s you top up each calendar month, then %s',
                $proTopup,
                self::dollars((string) $pro['topup_fee_cap_monthly']),
                self::percent((string) $pro['topup_fee_percent_above_cap']),
            )
            : $proTopup . ' of the amount';

        return [
            'card_price'           => self::dollars((string) $free['card_price']),
            'card_price_words'     => self::usDollars((string) $free['card_price']),
            'card_monthly_fee'     => self::dollars((string) $free['card_monthly_fee']),
            'topup_percent'        => self::percent($freeTopup),
            'partner_percent'      => self::percent($partner),
            'zelta_percent'        => self::percent($zelta),
            'pro_card_is_free'     => self::isZero((string) $pro['card_price']),
            'pro_card_price'       => self::dollars((string) $pro['card_price']),
            'pro_monthly_is_free'  => self::isZero((string) $pro['card_monthly_fee']),
            'pro_card_monthly_fee' => self::dollars((string) $pro['card_monthly_fee']),
            'pro_topup'            => $proTopupText,
        ];
    }

    /** "9.00" -> "$9", "47.90" -> "$47.90". */
    public static function dollars(string $amount): string
    {
        return '$' . self::trimCents($amount);
    }

    /** "9.00" -> "9 US dollars", "1.00" -> "1 US dollar". */
    public static function usDollars(string $amount): string
    {
        $number = self::trimCents($amount);

        return $number . ($number === '1' ? ' US dollar' : ' US dollars');
    }

    /** "2.0" -> "2%", "2.25" -> "2.25%", "1.50" -> "1.5%". */
    public static function percent(string $percent): string
    {
        $text = str_contains($percent, '.') ? rtrim(rtrim($percent, '0'), '.') : $percent;

        return ($text === '' ? '0' : $text) . '%';
    }

    private static function trimCents(string $amount): string
    {
        return str_ends_with($amount, '.00') ? substr($amount, 0, -3) : $amount;
    }

    private static function isZero(string $amount): bool
    {
        return is_numeric($amount) && bccomp($amount, '0', 2) === 0;
    }
}
