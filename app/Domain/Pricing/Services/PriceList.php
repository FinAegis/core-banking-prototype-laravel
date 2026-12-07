<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\CardIssuance\Providers\Lepo\LepoCardFees;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Throwable;

/**
 * The public price list the app renders its paywall and fee lines from
 * (GET /api/v1/pricing). Zelta's own prices come from config/pricing.php
 * (`price_list`); the card partner's monthly fee and its share of a top-up
 * come from config/cardissuance.php, so a change there needs no change here.
 *
 * Money is a decimal string with exactly two decimals ("0.20"). Percents are
 * percent strings with one or two decimals ("2.0", "1.75"). Only
 * free_transfers_per_month and Pro's top-up cap pair (topup_fee_cap_monthly,
 * topup_fee_percent_above_cap) may be null; the pair is null on free. The app drops the
 * whole list when one field does not match its patterns, so every value is
 * rounded here (half up) before it is sent. All arithmetic is bcmath.
 */
final class PriceList
{
    public const VERSION = 1;

    /**
     * @return array{
     *     version: int,
     *     currency: string,
     *     free: array<string, int|string|null>,
     *     pro: array<string, int|string|null>,
     *     starts_at: string|null
     * }
     */
    public function current(): array
    {
        $partnerPercent = self::round2(bcmul(LepoCardFees::topUpFeeFraction(), '100', 8));
        $partnerMonthly = bcdiv((string) LepoCardFees::monthlyFeeCents(), '100', 2);

        return [
            'version'   => self::VERSION,
            'currency'  => 'USD',
            'free'      => $this->plan('free', $partnerPercent, $partnerMonthly),
            'pro'       => $this->plan('pro', $partnerPercent, $partnerMonthly),
            'starts_at' => $this->startsAt()?->toIso8601String(),
        ];
    }

    /**
     * The configured start date of the new prices and of the sale of Zelta
     * Pro, or null when none is set or the value is not a date.
     */
    public function startsAt(): ?Carbon
    {
        $raw = config('pricing.price_list.starts_at');
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($raw))->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * True when no start date is set or it has passed. A value that is set
     * but is not a date counts as not started, so a typo never starts a sale.
     */
    public function hasStarted(): bool
    {
        $raw = config('pricing.price_list.starts_at');
        if (! is_string($raw) || trim($raw) === '') {
            return true;
        }

        $startsAt = $this->startsAt();

        return $startsAt !== null && ! $startsAt->isFuture();
    }

    /**
     * @param  numeric-string  $partnerPercent  rounded to two decimals
     * @return array<string, int|string|null>
     */
    private function plan(string $plan, string $partnerPercent, string $partnerMonthly): array
    {
        /** @var array<string, mixed> $config */
        $config = (array) config("pricing.price_list.{$plan}", []);

        $isPro = $plan === 'pro';

        $monthly = $isPro
            ? self::money(self::numeric($config['card_monthly_fee'] ?? null, 'pro.card_monthly_fee'))
            : $partnerMonthly;

        // Free: the partner's share plus Zelta's. Pro: set directly, with a
        // monthly cap and a percent above it.
        $topupPercent = $isPro
            ? self::percent(self::numeric($config['topup_fee_percent'] ?? null, 'pro.topup_fee_percent'))
            : self::percent(bcadd(
                $partnerPercent,
                self::round2(self::numeric($config['zelta_topup_percent'] ?? null, 'free.zelta_topup_percent')),
                2,
            ));
        $cap = $isPro ? self::optional($config['topup_fee_cap_monthly'] ?? null, 'pro.topup_fee_cap_monthly') : null;
        $aboveCap = $isPro ? self::optional($config['topup_fee_percent_above_cap'] ?? null, 'pro.topup_fee_percent_above_cap') : null;

        $freeTransfers = $config['free_transfers_per_month'] ?? null;

        return [
            'free_transfers_per_month'    => is_numeric($freeTransfers) ? max(0, (int) $freeTransfers) : null,
            'transfer_fee'                => self::money(self::numeric($config['transfer_fee'] ?? null, "{$plan}.transfer_fee")),
            'card_price'                  => self::money(self::numeric($config['card_price'] ?? null, "{$plan}.card_price")),
            'card_monthly_fee'            => $monthly,
            'topup_fee_percent'           => $topupPercent,
            'topup_partner_percent'       => self::percent($partnerPercent),
            'topup_fee_cap_monthly'       => $cap !== null ? self::money($cap) : null,
            'topup_fee_percent_above_cap' => $aboveCap !== null ? self::percent($aboveCap) : null,
            'bank_fee_percent'            => self::percent(self::numeric($config['bank_fee_percent'] ?? null, "{$plan}.bank_fee_percent")),
        ];
    }

    /**
     * A non-negative amount, rounded half up to the cent: "0.2" -> "0.20".
     *
     * @param  numeric-string  $amount
     */
    public static function money(string $amount): string
    {
        return self::round2($amount);
    }

    /**
     * A non-negative percent below 100, rounded half up to two decimals and
     * written with one or two decimals: "2" -> "2.0", "1.50" -> "1.5",
     * "1.2345" -> "1.23".
     *
     * @param  numeric-string  $percent
     */
    public static function percent(string $percent): string
    {
        $rounded = self::round2($percent);
        if (bccomp($rounded, '100', 2) !== -1) {
            throw new InvalidArgumentException("Percent {$percent} is not below 100.");
        }

        return str_ends_with($rounded, '0') ? substr($rounded, 0, -1) : $rounded;
    }

    /**
     * Half up to two decimals, for non-negative values.
     *
     * @param  numeric-string  $value
     * @return numeric-string
     */
    private static function round2(string $value): string
    {
        return bcadd($value, '0.005', 2);
    }

    /**
     * A setting that may be left empty (null or ""), else a non-negative
     * decimal.
     *
     * @return numeric-string|null
     */
    private static function optional(mixed $value, string $key): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return self::numeric($value, $key);
    }

    /**
     * @return numeric-string
     */
    private static function numeric(mixed $value, string $key): string
    {
        $text = is_string($value) || is_int($value) ? trim((string) $value) : '';
        if (preg_match('/^\d+(\.\d+)?$/', $text) !== 1 || ! is_numeric($text)) {
            throw new InvalidArgumentException("pricing.price_list.{$key} must be a non-negative decimal.");
        }

        return $text;
    }
}
