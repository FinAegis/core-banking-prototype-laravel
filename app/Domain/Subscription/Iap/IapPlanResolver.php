<?php

declare(strict_types=1);

namespace App\Domain\Subscription\Iap;

/**
 * Maps a verified store purchase to the Zelta Pro plan the app knows:
 * pro_monthly, pro_semiannual or pro_annual. The plan always comes from what
 * the store verified (Apple's product id, Google's product id and base plan),
 * never from what the client says.
 *
 * Apple: one product per period (config subscription.iap.apple.product_ids).
 * Google: one subscription (subscription_id, default zelta_pro) with a base
 * plan per period (base_plans). The older Google product ids per period
 * (product_ids) still map, for purchases made before the base plans.
 */
final class IapPlanResolver
{
    public const PLAN_MONTHLY = 'pro_monthly';

    public const PLAN_SEMIANNUAL = 'pro_semiannual';

    public const PLAN_ANNUAL = 'pro_annual';

    public const PLANS = [self::PLAN_MONTHLY, self::PLAN_SEMIANNUAL, self::PLAN_ANNUAL];

    /** Config key of a product id → plan. */
    private const PRODUCT_KEYS = [
        'monthly_pro'    => self::PLAN_MONTHLY,
        'semiannual_pro' => self::PLAN_SEMIANNUAL,
        'annual_pro'     => self::PLAN_ANNUAL,
    ];

    /** Config key of a Google base plan → plan. */
    private const BASE_PLAN_KEYS = [
        'monthly'    => self::PLAN_MONTHLY,
        'semiannual' => self::PLAN_SEMIANNUAL,
        'annual'     => self::PLAN_ANNUAL,
    ];

    public function forApple(string $productId): ?string
    {
        return $this->fromMap((array) config('subscription.iap.apple.product_ids', []), self::PRODUCT_KEYS, $productId);
    }

    public function forGoogle(string $productId, ?string $basePlanId): ?string
    {
        if ($productId === '') {
            return null;
        }

        $subscriptionId = (string) config('subscription.iap.google.subscription_id', '');
        if ($subscriptionId !== '' && $productId === $subscriptionId) {
            return $basePlanId === null || $basePlanId === ''
                ? null
                : $this->fromMap((array) config('subscription.iap.google.base_plans', []), self::BASE_PLAN_KEYS, $basePlanId);
        }

        return $this->fromMap((array) config('subscription.iap.google.product_ids', []), self::PRODUCT_KEYS, $productId);
    }

    /**
     * The period word of a plan (monthly, semiannual, annual), or null.
     */
    public static function period(?string $plan): ?string
    {
        return match ($plan) {
            self::PLAN_MONTHLY    => 'monthly',
            self::PLAN_SEMIANNUAL => 'semiannual',
            self::PLAN_ANNUAL     => 'annual',
            default               => null,
        };
    }

    /**
     * @param array<mixed>          $configured config key → store id
     * @param array<string, string> $keys       config key → plan
     */
    private function fromMap(array $configured, array $keys, string $storeId): ?string
    {
        if ($storeId === '') {
            return null;
        }

        foreach ($keys as $key => $plan) {
            $value = $configured[$key] ?? null;
            if (is_string($value) && $value !== '' && $value === $storeId) {
                return $plan;
            }
        }

        return null;
    }
}
