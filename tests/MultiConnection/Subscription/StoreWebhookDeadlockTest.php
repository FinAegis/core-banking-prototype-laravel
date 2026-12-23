<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Subscription;

use App\Domain\Subscription\Models\ProcessedWebhookEvent;
use App\Domain\Subscription\Webhooks\AppleNotificationsWebhookController;
use App\Domain\Subscription\Webhooks\GooglePlayWebhookController;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use PDOException;

// The store always gets a 200 and never sends the notification again, so a
// deadlock with another request must not lose it.
it('handles the store notification again after a deadlock', function (string $controller, array $body): void {
    $failures = 1;
    ProcessedWebhookEvent::creating(function () use (&$failures): void {
        if ($failures-- > 0) {
            throw new QueryException('mysql', 'insert', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
        }
    });

    app($controller)->handle(Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($body)));

    expect(ProcessedWebhookEvent::query()->pluck('event_id')->all())->toBe(['store-1']);
})->with([
    'apple'  => [AppleNotificationsWebhookController::class, ['notificationType' => 'PRICE_INCREASE', 'notificationUUID' => 'store-1', 'data' => []]],
    'google' => [GooglePlayWebhookController::class, ['message' => ['messageId' => 'store-1', 'data' => base64_encode('{"testNotification":{"version":"1.0"}}')]]],
]);
