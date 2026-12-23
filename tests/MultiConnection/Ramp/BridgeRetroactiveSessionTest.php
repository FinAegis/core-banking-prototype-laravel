<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Ramp;

use App\Domain\Compliance\Kyc\Models\BridgeCustomer;
use App\Http\Controllers\Api\V1\BridgeWebhookController;
use App\Models\RampSession;
use App\Models\User;
use ReflectionMethod;
use Tests\MultiConnection\MultiConnectionTestCase;

it('creates one session when two events of one deposit arrive at once', function (): void {
    /** @var MultiConnectionTestCase $this */
    BridgeCustomer::query()->forceCreate([
        'user_id'            => User::factory()->createOne()->id,
        'bridge_customer_id' => 'cust_mc',
        'virtual_account_id' => 'va_mc',
        'kyc_status'         => 'approved',
    ]);
    $event = fn () => (new ReflectionMethod(BridgeWebhookController::class, 'dispatchRampEvent'))->invoke(
        app(BridgeWebhookController::class),
        ['type' => 'virtual_account.activity', 'data' => ['object' => [
            'virtual_account_id' => 'va_mc', 'destination_amount' => '99.25', 'source_amount' => '100.00', 'source_currency' => 'usd',
        ]]],
    );
    $waited = null;
    $armed = true;
    RampSession::creating(function () use (&$armed, &$waited, $event): void {
        if ($armed) {
            $armed = false;
            $waited = $this->competeWith($event);
        }
    });

    $event();
    $event();

    expect($waited)->not->toBeNull()
        ->and(RampSession::query()->where('provider_session_id', 'bridge_va_va_mc')->count())->toBe(1);
});
