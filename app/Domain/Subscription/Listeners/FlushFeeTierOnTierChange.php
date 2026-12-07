<?php

declare(strict_types=1);

namespace App\Domain\Subscription\Listeners;

use App\Domain\Pricing\Services\FeeResolverService;
use App\Domain\Subscription\Events\SubscriptionTierChanged;

/**
 * The fee tier is cached per user for five minutes. When a subscription
 * changes, the next fee must already be the new tier's, so the cache entry
 * goes at once (not queued).
 */
final class FlushFeeTierOnTierChange
{
    public function __construct(private readonly FeeResolverService $fees)
    {
    }

    public function handle(SubscriptionTierChanged $event): void
    {
        $this->fees->flushUserId($event->userId);
    }
}
