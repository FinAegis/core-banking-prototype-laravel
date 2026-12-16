<?php

declare(strict_types=1);

namespace Plugins\Zelta\PaymentAnalytics;

use App\Infrastructure\Plugins\Contracts\PluginHookInterface;
use App\Infrastructure\Plugins\PluginHookManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;

/**
 * Payment Analytics Plugin — Example plugin demonstrating hook listeners.
 *
 * Listens to payment.completed and payment.failed hooks to track
 * real-time payment metrics in cache.
 */
class ServiceProvider extends BaseServiceProvider
{
    public function boot(): void
    {
        /** @var PluginHookManager $hookManager */
        $hookManager = $this->app->make(PluginHookManager::class);

        $hookManager->register(new PaymentCompletedListener());
        $hookManager->register(new PaymentFailedListener());
    }
}

/**
 * Tracks successful payments — increments counters and running totals.
 */
class PaymentCompletedListener implements PluginHookInterface
{
    public function getHookName(): string
    {
        return 'payment.completed';
    }

    public function getPriority(): int
    {
        return 10;
    }

    public function handle(array $payload): void
    {
        // The amount comes as a decimal string or a whole number. A float or
        // anything else counts as zero, so money is never rounded.
        $rawAmount = $payload['amount'] ?? '0';
        $candidate = is_int($rawAmount) ? (string) $rawAmount : $rawAmount;
        $amount = is_string($candidate) && is_numeric($candidate) && preg_match('/^\d+(\.\d+)?$/', $candidate) === 1
            ? $candidate
            : '0';
        $currency = $payload['currency'] ?? 'USD';

        // Daily counters. Cache::add creates each key first, so concurrent
        // increments never race on a missing key.
        $dateKey = now()->format('Y-m-d');
        $ttl = now()->addDays(2);
        Cache::add("plugin:payment_analytics:completed:{$dateKey}", 0, $ttl);
        Cache::increment("plugin:payment_analytics:completed:{$dateKey}");

        // The volume is kept in minor units and computed with bcmath, never
        // with a float.
        Cache::add("plugin:payment_analytics:volume:{$dateKey}", 0, $ttl);
        Cache::increment("plugin:payment_analytics:volume:{$dateKey}", (int) bcmul($amount, '100', 0));

        Log::debug('PaymentAnalytics: payment tracked', [
            'amount'   => $amount,
            'currency' => $currency,
        ]);
    }
}

/**
 * Tracks failed payments for error rate calculation.
 */
class PaymentFailedListener implements PluginHookInterface
{
    public function getHookName(): string
    {
        return 'payment.failed';
    }

    public function getPriority(): int
    {
        return 10;
    }

    public function handle(array $payload): void
    {
        $dateKey = now()->format('Y-m-d');
        Cache::add("plugin:payment_analytics:failed:{$dateKey}", 0, now()->addDays(2));
        Cache::increment("plugin:payment_analytics:failed:{$dateKey}");

        Log::debug('PaymentAnalytics: failed payment tracked', [
            'reason' => $payload['error'] ?? 'unknown',
        ]);
    }
}
