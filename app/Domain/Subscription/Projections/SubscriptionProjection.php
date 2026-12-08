<?php

/**
 * SubscriptionProjection — unified entitlements read model (Plan B Backend-Q1).
 *
 * Slice 1 read Cashier subscriptions only; slice 2 unions in IAP rows from
 * `iap_subscriptions` without changing the wire shape. `source` carries
 * `stripe_web`, `apple_iap`, or `google_play`; the conflict gate
 * `hasActiveProSubscription(..., source: 'iap')` returns the OR of apple and
 * google IAP rows so slice 1's existing call sites become accurate.
 *
 * Read-time union (rather than a materialised projection) per §8.4 of the
 * spec — cached version is deferred.
 */

declare(strict_types=1);

namespace App\Domain\Subscription\Projections;

use App\Domain\Subscription\Iap\IapPlanResolver;
use App\Domain\Subscription\Models\IapReceipt;
use App\Domain\Subscription\Models\IapSubscription;
use App\Domain\Subscription\Models\IapSubscriptionEvent;
use App\Domain\Subscription\Models\ProGift;
use App\Domain\Subscription\Models\TrialCardFingerprint;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Cashier\Subscription as CashierSubscription;

final class SubscriptionProjection
{
    public const GIFT_PLAN = 'pro_gift';

    public const GIFT_SOURCE = 'gift_code';

    /**
     * @return array{
     *     tier: string,
     *     status: string|null,
     *     source: string|null,
     *     plan: string|null,
     *     currentPeriodEnd: string|null,
     *     trialEndsAt: string|null,
     *     cancelledAtPeriodEnd: bool,
     *     pausedUntil: string|null
     * }
     */
    public function for(User $user): array
    {
        $paid = $this->paidShape($user);
        if ($paid['tier'] === 'pro') {
            return $paid;
        }

        // A gift gives Pro only while nothing paid does.
        return $this->giftShape($user) ?? $paid;
    }

    /**
     * @return array{
     *     tier: string,
     *     status: string|null,
     *     source: string|null,
     *     plan: string|null,
     *     currentPeriodEnd: string|null,
     *     trialEndsAt: string|null,
     *     cancelledAtPeriodEnd: bool,
     *     pausedUntil: string|null
     * }
     */
    private function paidShape(User $user): array
    {
        $stripeShape = $this->stripeShape($user);
        $iapShape = $this->iapShape($user);

        // Pick the source with the later currentPeriodEnd. If only one source
        // is present, that one wins. The conflict gate at /iap/verify and
        // /checkout time should already prevent a true two-source race, but
        // defensive code here matches the §5.8 union rule.
        if ($iapShape === null) {
            return $stripeShape;
        }

        if ($stripeShape['tier'] === 'free') {
            return $iapShape;
        }

        $stripeEnd = $stripeShape['currentPeriodEnd'];
        $iapEnd = $iapShape['currentPeriodEnd'];

        if ($stripeEnd === null) {
            return $iapShape;
        }
        if ($iapEnd === null) {
            return $stripeShape;
        }

        return Carbon::parse($iapEnd)->gt(Carbon::parse($stripeEnd))
            ? $iapShape
            : $stripeShape;
    }

    /**
     * The subscription record in the app's shape (GET /api/v1/subscription/me
     * data and the /iap/verify answer), or null when the user is on the free
     * plan. snake_case keys; the app's client camelizes them.
     *
     * plan: pro_monthly|pro_semiannual|pro_annual, or pro_gift for a gift;
     * status: active|cancelled_at_period_end|paused|payment_failed_in_grace;
     * source: apple_iap|google_play|stripe_web, or gift_code for a gift. The
     * app drops a record with any other value, so a subscription whose plan
     * cannot be told gives null here. A gift shows only when nothing paid
     * does.
     *
     * @return array{
     *     id: string,
     *     plan: string,
     *     status: string,
     *     source: string,
     *     current_period_ends_at: string|null,
     *     cancelled_at_period_end: bool,
     *     paused_until: string|null,
     *     grace_end_date: string|null,
     *     trial_ends_at: string|null
     * }|null
     */
    public function record(User $user): ?array
    {
        $iap = $this->liveIapRow($user);
        $iapRecord = $iap !== null ? $this->recordForIap($iap) : null;

        $stripe = $user->subscription('default');
        $stripeRecord = $stripe !== null && $stripe->valid() ? $this->recordForStripe($stripe) : null;

        if ($iapRecord === null && $stripeRecord === null) {
            return $this->giftRecord($user);
        }

        if ($iapRecord === null || $stripeRecord === null) {
            return $iapRecord ?? $stripeRecord;
        }

        // Both (the conflict gates should prevent it): the later period end.
        $stripeEnd = $stripeRecord['current_period_ends_at'];
        $iapEnd = $iapRecord['current_period_ends_at'];
        if ($stripeEnd === null || $iapEnd === null) {
            return $stripeEnd === null ? $iapRecord : $stripeRecord;
        }

        return Carbon::parse($iapEnd)->gt(Carbon::parse($stripeEnd)) ? $iapRecord : $stripeRecord;
    }

    /**
     * GET /api/v1/me/entitlements: who is Pro, in the app's shape.
     *
     * features: analytics_export (tax and spending reports) and
     * priority_support, both true on Pro. trial_eligible is true only for a
     * user who never had any subscription (store or Stripe) and whose card
     * never had a trial. expires_at is the period end on Pro, else null.
     * period (monthly|semiannual|annual) and auto_renew are null on the free
     * plan or when not known.
     *
     * @return array{
     *     version: int,
     *     tier: string,
     *     features: array{analytics_export: bool, priority_support: bool},
     *     trial_eligible: bool,
     *     expires_at: string|null,
     *     period: string|null,
     *     auto_renew: bool|null
     * }
     */
    public function entitlements(User $user): array
    {
        $legacy = $this->for($user);
        $isPro = $legacy['tier'] === 'pro';
        // A paused subscription shows a record but gives no Pro.
        $record = $isPro ? $this->record($user) : null;

        return [
            'version'  => 1,
            'tier'     => $isPro ? 'pro' : 'free',
            'features' => [
                'analytics_export' => $isPro,
                'priority_support' => $isPro,
            ],
            'trial_eligible' => $this->isTrialEligible($user),
            'expires_at'     => $isPro ? ($record['current_period_ends_at'] ?? $legacy['currentPeriodEnd']) : null,
            'period'         => $record !== null ? IapPlanResolver::period($record['plan']) : null,
            'auto_renew'     => $record !== null ? ! $record['cancelled_at_period_end'] : null,
        ];
    }

    /**
     * A free trial is offered once per person: never to a user who had any
     * store or Stripe subscription, nor to one whose card already had one.
     */
    public function isTrialEligible(User $user): bool
    {
        if (IapSubscription::query()->where('user_id', $user->id)->exists()) {
            return false;
        }

        if ($user->subscriptions()->exists()) {
            return false;
        }

        return ! TrialCardFingerprint::query()
            ->where(static function ($query) use ($user): void {
                $query->where('first_user_id', $user->id)->orWhere('last_user_id', $user->id);
            })
            ->exists();
    }

    /**
     * The record of one store subscription row: paused when paused (or on
     * hold), else only while the row gives Pro (IapSubscription::givesPro);
     * null otherwise or when its plan cannot be told.
     *
     * @return array{
     *     id: string,
     *     plan: string,
     *     status: string,
     *     source: string,
     *     current_period_ends_at: string|null,
     *     cancelled_at_period_end: bool,
     *     paused_until: string|null,
     *     grace_end_date: string|null,
     *     trial_ends_at: string|null
     * }|null
     */
    public function recordForIap(IapSubscription $sub): ?array
    {
        $cancelled = (bool) $sub->cancel_at_period_end;
        $givesPro = $sub->givesPro();
        $status = match (true) {
            $sub->status === IapSubscription::STATUS_PAUSED       => 'paused',
            ! $givesPro                                           => null,
            $sub->status === IapSubscription::STATUS_GRACE_PERIOD => 'payment_failed_in_grace',
            $cancelled                                            => 'cancelled_at_period_end',
            default                                               => 'active',
        };
        $plan = $this->wirePlanForIap($sub);

        if ($status === null || $plan === null) {
            return null;
        }

        // The app drops a record without a period end. A paused row may have
        // none (Pro rows always do: givesPro() needs one), so it falls back to
        // the date the pause ends; with neither there is no record.
        $periodEnd = $sub->current_period_ends_at
            ?? ($status === 'paused' ? $sub->paused_until : null);
        if ($periodEnd === null) {
            return null;
        }

        return [
            'id'                      => (string) $sub->id,
            'plan'                    => $plan,
            'status'                  => $status,
            'source'                  => $sub->store === IapSubscription::STORE_APPLE ? 'apple_iap' : 'google_play',
            'current_period_ends_at'  => $periodEnd->toIso8601String(),
            'cancelled_at_period_end' => $cancelled,
            'paused_until'            => $sub->paused_until?->toIso8601String(),
            // While a renewal payment failed, the store keeps Pro until the
            // period end it reports (Google moves it to the end of grace).
            'grace_end_date' => $status === 'payment_failed_in_grace' ? $periodEnd->toIso8601String() : null,
            'trial_ends_at'  => $sub->trial_ends_at?->toIso8601String(),
        ];
    }

    /**
     * The plan of a store subscription row: the stored column (from the
     * verified receipt), else the latest receipt's product for rows made
     * before the column existed.
     */
    public function wirePlanForIap(IapSubscription $sub): ?string
    {
        if (is_string($sub->plan) && in_array($sub->plan, IapPlanResolver::PLANS, true)) {
            return $sub->plan;
        }

        /** @var IapReceipt|null $receipt */
        $receipt = IapReceipt::query()
            ->where('iap_subscription_id', $sub->id)
            ->orderByDesc('id')
            ->first();
        if ($receipt === null) {
            return null;
        }

        $resolver = new IapPlanResolver();
        if ($sub->store === IapSubscription::STORE_APPLE) {
            return $resolver->forApple((string) $receipt->product_id);
        }

        // Google's single subscription product needs the base plan: the one
        // stored with the latest verify or notification event that has one.
        return $resolver->forGoogle((string) $receipt->product_id, $this->storedGoogleBasePlan($sub));
    }

    private function storedGoogleBasePlan(IapSubscription $sub): ?string
    {
        $events = IapSubscriptionEvent::query()
            ->where('aggregate_uuid', $sub->id)
            ->orderByDesc('aggregate_version')
            ->limit(20)
            ->get();

        foreach ($events as $event) {
            $payload = (array) $event->event_payload;
            if (isset($payload['basePlanId']) && is_string($payload['basePlanId']) && $payload['basePlanId'] !== '') {
                return $payload['basePlanId'];
            }
        }

        return null;
    }

    /**
     * Cross-source conflict gate. Slice 2 wires the IAP source.
     *
     * - `stripe`         → Cashier-active subscription
     * - `apple`          → live `iap_subscriptions` row with store=apple
     * - `google`         → same with store=google
     * - `iap`            → OR of apple+google (used by the slice 1 Stripe-side gate)
     */
    public function hasActiveProSubscription(User $user, string $source): bool
    {
        if ($source === 'stripe') {
            $subscription = $user->subscription('default');

            return $subscription !== null && $subscription->valid();
        }

        $query = IapSubscription::query()
            ->where('user_id', $user->id)
            ->whereIn('status', IapSubscription::ALIVE_STATUSES);

        if ($source === IapSubscription::STORE_APPLE) {
            $query->where('store', IapSubscription::STORE_APPLE);
        } elseif ($source === IapSubscription::STORE_GOOGLE) {
            $query->where('store', IapSubscription::STORE_GOOGLE);
        }
        // For 'iap' (or any other value) — no further filter; the alive-status
        // filter alone narrows correctly.

        return $query->exists();
    }

    /**
     * @return array{
     *     tier: string,
     *     status: string|null,
     *     source: string|null,
     *     plan: string|null,
     *     currentPeriodEnd: string|null,
     *     trialEndsAt: string|null,
     *     cancelledAtPeriodEnd: bool,
     *     pausedUntil: string|null
     * }
     */
    private function stripeShape(User $user): array
    {
        $subscription = $user->subscription('default');

        if ($subscription === null) {
            return [
                'tier'                 => 'free',
                'status'               => null,
                'source'               => null,
                'plan'                 => null,
                'currentPeriodEnd'     => null,
                'trialEndsAt'          => null,
                'cancelledAtPeriodEnd' => false,
                'pausedUntil'          => null,
            ];
        }

        $isPro = $subscription->valid();
        $cancelledAtPeriodEnd = $subscription->ends_at !== null
            && Carbon::parse($subscription->ends_at)->isFuture();

        return [
            'tier'             => $isPro ? 'pro' : 'free',
            'status'           => (string) $subscription->stripe_status,
            'source'           => 'stripe_web',
            'plan'             => $this->planFromPriceId((string) $subscription->stripe_price),
            'currentPeriodEnd' => $this->currentPeriodEnd($subscription)?->toIso8601String(),
            'trialEndsAt'      => $subscription->trial_ends_at !== null
                ? Carbon::parse($subscription->trial_ends_at)->toIso8601String()
                : null,
            'cancelledAtPeriodEnd' => $cancelledAtPeriodEnd,
            'pausedUntil'          => null,
        ];
    }

    /**
     * Read the most recent alive IAP row (apple OR google). Returns null when
     * the user has no live IAP subscription.
     *
     * @return array{
     *     tier: string,
     *     status: string|null,
     *     source: string|null,
     *     plan: string|null,
     *     currentPeriodEnd: string|null,
     *     trialEndsAt: string|null,
     *     cancelledAtPeriodEnd: bool,
     *     pausedUntil: string|null
     * }|null
     */
    private function iapShape(User $user): ?array
    {
        /** @var IapSubscription|null $sub */
        $sub = IapSubscription::query()
            ->where('user_id', $user->id)
            ->whereIn('status', IapSubscription::PRO_STATUSES)
            ->where('current_period_ends_at', '>', now())
            ->orderByDesc('current_period_ends_at')
            ->first();

        if ($sub === null) {
            return null;
        }

        $source = $sub->store === IapSubscription::STORE_APPLE ? 'apple_iap' : 'google_play';

        return [
            'tier'                 => 'pro',
            'status'               => $sub->status,
            'source'               => $source,
            'plan'                 => $this->planForIapSubscription($sub),
            'currentPeriodEnd'     => $sub->current_period_ends_at?->toIso8601String(),
            'trialEndsAt'          => $sub->trial_ends_at?->toIso8601String(),
            'cancelledAtPeriodEnd' => (bool) $sub->cancel_at_period_end,
            'pausedUntil'          => $sub->paused_until?->toIso8601String(),
        ];
    }

    private function planForIapSubscription(IapSubscription $sub): ?string
    {
        // Best-effort: read the most recent receipt's product_id and reverse-map.
        // We avoid the FK round-trip from the projection hot path and instead
        // rely on the tier column (we currently only support `pro`); the plan
        // field reflects monthly vs annual via the trial/period heuristic.
        $store = $sub->store;
        $map = (array) config("subscription.iap.{$store}.product_ids", []);

        if ($map === []) {
            return null;
        }

        // Without joining receipts we can't map exactly — but the most recent
        // receipt's product_id is the authoritative source. Fall back to a
        // single lookup; this is acceptable for v1.3.0 traffic levels.
        /** @var IapReceipt|null $receipt */
        $receipt = IapReceipt::query()
            ->where('iap_subscription_id', $sub->id)
            ->orderByDesc('id')
            ->first();

        if ($receipt === null) {
            return null;
        }

        foreach ($map as $plan => $productId) {
            if ((string) $productId === (string) $receipt->product_id) {
                return (string) $plan;
            }
        }

        return null;
    }

    /**
     * @return array{
     *     id: string,
     *     plan: string,
     *     status: string,
     *     source: string,
     *     current_period_ends_at: string|null,
     *     cancelled_at_period_end: bool,
     *     paused_until: string|null,
     *     grace_end_date: string|null,
     *     trial_ends_at: string|null
     * }|null
     */
    private function recordForStripe(CashierSubscription $subscription): ?array
    {
        $plan = match ($this->planFromPriceId((string) $subscription->stripe_price)) {
            'monthly_pro' => IapPlanResolver::PLAN_MONTHLY,
            'annual_pro'  => IapPlanResolver::PLAN_ANNUAL,
            default       => null,
        };
        $cancelled = $subscription->ends_at !== null && Carbon::parse($subscription->ends_at)->isFuture();
        $status = match ((string) $subscription->stripe_status) {
            'active', 'trialing' => $cancelled ? 'cancelled_at_period_end' : 'active',
            'past_due'           => 'payment_failed_in_grace',
            default              => null,
        };

        if ($plan === null || $status === null) {
            return null;
        }

        return [
            'id'                      => (string) $subscription->stripe_id,
            'plan'                    => $plan,
            'status'                  => $status,
            'source'                  => 'stripe_web',
            'current_period_ends_at'  => $this->currentPeriodEnd($subscription)?->toIso8601String(),
            'cancelled_at_period_end' => $cancelled,
            'paused_until'            => null,
            'grace_end_date'          => null,
            'trial_ends_at'           => $subscription->trial_ends_at !== null
                ? Carbon::parse($subscription->trial_ends_at)->toIso8601String()
                : null,
        ];
    }

    /**
     * The store row the record shows: the one giving Pro, else a paused one
     * (shown as paused, with no Pro).
     */
    private function activeGift(User $user): ?ProGift
    {
        /** @var ProGift|null $gift */
        $gift = ProGift::query()
            ->where('user_id', $user->id)
            ->active()
            ->orderByDesc('ends_at')
            ->first();

        return $gift;
    }

    /**
     * @return array{
     *     tier: string,
     *     status: string|null,
     *     source: string|null,
     *     plan: string|null,
     *     currentPeriodEnd: string|null,
     *     trialEndsAt: string|null,
     *     cancelledAtPeriodEnd: bool,
     *     pausedUntil: string|null
     * }|null
     */
    private function giftShape(User $user): ?array
    {
        $gift = $this->activeGift($user);
        if ($gift === null) {
            return null;
        }

        return [
            'tier'                 => 'pro',
            'status'               => 'active',
            'source'               => self::GIFT_SOURCE,
            'plan'                 => self::GIFT_PLAN,
            'currentPeriodEnd'     => $gift->ends_at->toIso8601String(),
            'trialEndsAt'          => null,
            'cancelledAtPeriodEnd' => true,
            'pausedUntil'          => null,
        ];
    }

    /**
     * A gift in the app's record shape. Status stays active (the app offers
     * Reactivate for cancelled_at_period_end, which a gift cannot do), and
     * cancelled_at_period_end is true because a gift does not renew.
     *
     * @return array{
     *     id: string,
     *     plan: string,
     *     status: string,
     *     source: string,
     *     current_period_ends_at: string|null,
     *     cancelled_at_period_end: bool,
     *     paused_until: string|null,
     *     grace_end_date: string|null,
     *     trial_ends_at: string|null
     * }|null
     */
    private function giftRecord(User $user): ?array
    {
        $gift = $this->activeGift($user);
        if ($gift === null) {
            return null;
        }

        return [
            'id'                      => (string) $gift->id,
            'plan'                    => self::GIFT_PLAN,
            'status'                  => 'active',
            'source'                  => self::GIFT_SOURCE,
            'current_period_ends_at'  => $gift->ends_at->toIso8601String(),
            'cancelled_at_period_end' => true,
            'paused_until'            => null,
            'grace_end_date'          => null,
            'trial_ends_at'           => null,
        ];
    }

    private function liveIapRow(User $user): ?IapSubscription
    {
        /** @var IapSubscription|null $sub */
        $sub = IapSubscription::query()
            ->where('user_id', $user->id)
            ->whereIn('status', IapSubscription::PRO_STATUSES)
            ->where('current_period_ends_at', '>', now())
            ->orderByDesc('current_period_ends_at')
            ->first();
        if ($sub !== null) {
            return $sub;
        }

        /** @var IapSubscription|null $paused */
        $paused = IapSubscription::query()
            ->where('user_id', $user->id)
            ->where('status', IapSubscription::STATUS_PAUSED)
            ->orderByDesc('updated_at')
            ->first();

        return $paused;
    }

    private function currentPeriodEnd(CashierSubscription $subscription): ?Carbon
    {
        $candidate = $subscription->ends_at
            ?? ($subscription->trial_ends_at !== null
                && Carbon::parse($subscription->trial_ends_at)->isFuture()
                ? $subscription->trial_ends_at
                : null);

        return $candidate !== null ? Carbon::parse($candidate) : null;
    }

    private function planFromPriceId(string $priceId): ?string
    {
        $prices = (array) config('services.stripe.subscription_prices', []);

        foreach ($prices as $plan => $configuredPrice) {
            if ((string) $configuredPrice === $priceId && $configuredPrice !== '') {
                return (string) $plan;
            }
        }

        return null;
    }
}
