<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Listeners;

use App\Domain\CardIssuance\Events\Broadcast\CardOnboardingUpdated;
use App\Domain\CardIssuance\Services\CardPushNotifications;

/**
 * The phone notification for a card application step, next to the live
 * update the open app gets. Only the steps the person acts on are sent.
 */
final class PushCardOnboardingStep
{
    public function __construct(private readonly CardPushNotifications $pushes)
    {
    }

    public function handle(CardOnboardingUpdated $event): void
    {
        $this->pushes->onboardingStepChanged($event->userId, $event->step);
    }
}
