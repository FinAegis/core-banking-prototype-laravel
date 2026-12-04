<?php

declare(strict_types=1);

namespace App\Domain\Mobile\Services;

use App\Domain\Mobile\Models\MobileDevice;
use App\Domain\Mobile\Models\MobilePushNotification;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Tells the account's other devices when it signs in on a new device. The
 * first device of an account and the same device again send nothing. The
 * new device itself is not told, because the person is holding it.
 */
final class SignInPushNotifications
{
    public const TYPE = MobilePushNotification::TYPE_SECURITY_LOGIN;

    public function __construct(private readonly PushNotificationService $push)
    {
    }

    public function newDevice(MobileDevice $device): void
    {
        $others = MobileDevice::query()
            ->where('user_id', $device->user_id)
            ->where('id', '!=', $device->id)
            ->active()
            ->withPushToken()
            ->get();
        if ($others->isEmpty()) {
            return;
        }

        if (! Cache::add("mobile:push:sign-in:{$device->id}", 1, now()->addDays(2))) {
            return;
        }

        $model = is_string($device->device_model) && trim($device->device_model) !== '' ? trim($device->device_model) : null;
        $body = 'Someone signed in to your account on ' . ($model ?? 'a new device') . '. If this was not you, contact support.';

        foreach ($others as $other) {
            try {
                $this->push->sendToDevice($other, self::TYPE, 'New sign-in', $body, ['type' => self::TYPE]);
            } catch (Throwable) {
                // A push that cannot be sent never stops the sign-in.
            }
        }
    }
}
