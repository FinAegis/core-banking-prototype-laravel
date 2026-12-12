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
     * The full days of notice before the start day. Lithuanian law counts a
     * period from the day after the event, so the start day may be no earlier
     * than the start (UTC) of day NOTICE_MIN_DAYS + 1 after the notice day.
     */
    public const NOTICE_MIN_DAYS = 30;

    /**
     * @return array{
     *     version: int,
     *     currency: string,
     *     free: array<string, int|string|null>,
     *     pro: array<string, int|string|null>,
     *     starts_at: string|null,
     *     notice_at: string|null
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
            'notice_at' => $this->noticeAt()?->toIso8601String(),
        ];
    }

    /**
     * The configured start date of the new prices and of the sale of Zelta
     * Pro, or null when none is set or the value is not a date.
     */
    public function startsAt(): ?Carbon
    {
        return self::date(config('pricing.price_list.starts_at'));
    }

    /**
     * The notice day (PRICING_NOTICE_AT): from it the Zelta Terms show the new
     * fees and the price page is served. Null when none is set, when it or
     * the start day is not a date, or when the start day leaves fewer than
     * NOTICE_MIN_DAYS full days after it, because our Terms promise that
     * much notice.
     */
    public function noticeAt(): ?Carbon
    {
        return $this->noticeProblem() === null ? self::date(config('pricing.price_list.notice_at')) : null;
    }

    /**
     * True from the notice day on, when the notice day counts.
     */
    public function noticeIsPublished(): bool
    {
        $noticeAt = $this->noticeAt();

        return $noticeAt !== null && ! $noticeAt->isFuture();
    }

    /**
     * True when Zelta's prices are in force for everyone: the start day has
     * passed and a notice day that counts came before it. The global fee
     * switch and the sale of Zelta Pro wait for this, so a fee is never
     * charged, and Pro never sold, without the notice and the Terms 4.5.
     */
    public function pricesInForce(): bool
    {
        $startsAt = $this->startsAt();

        return $startsAt !== null && ! $startsAt->isFuture() && $this->noticeAt() !== null;
    }

    /**
     * Why a set notice day does not count, or null when it counts or none is
     * set. Read by ops:verify-env.
     */
    public function noticeProblem(): ?string
    {
        $raw = config('pricing.price_list.notice_at');
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $noticeAt = self::date($raw);
        if ($noticeAt === null) {
            return 'PRICING_NOTICE_AT is not a date.';
        }

        $startsAt = $this->startsAt();
        if ($startsAt === null) {
            return 'PRICING_NOTICE_AT is set, but PRICING_STARTS_AT is empty or not a date.';
        }

        if ($startsAt->lt($noticeAt->copy()->startOfDay()->addDays(self::NOTICE_MIN_DAYS + 1))) {
            return sprintf(
                'PRICING_STARTS_AT (%s) leaves fewer than %d full days after PRICING_NOTICE_AT (%s); the start must be no earlier than the start of the next day after those days.',
                $startsAt->toIso8601String(),
                self::NOTICE_MIN_DAYS,
                $noticeAt->toIso8601String(),
            );
        }

        return null;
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
     * A configured date in UTC, or null when it is empty or not a date. Only
     * a calendar date (ISO 8601, "2027-01-15" or with a time) counts: a
     * relative value such as "next week" would move every day.
     */
    private static function date(mixed $raw): ?Carbon
    {
        if (! is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}/', trim($raw)) !== 1) {
            return null;
        }

        try {
            return Carbon::parse(trim($raw))->utc();
        } catch (Throwable) {
            return null;
        }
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
