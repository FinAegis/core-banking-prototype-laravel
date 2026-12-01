<?php

/**
 * Registering wallet addresses queues follow-up work (Bridge virtual
 * account, Helius and Alchemy webhook sync). Production uses a Redis queue,
 * which serializes every job. A queued closure that captured an observer and
 * its HTTP services could not be stored, and the whole registration failed
 * with 500, so no address was saved for any new user.
 */

declare(strict_types=1);

use App\Domain\Relayer\Models\SmartAccount;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

const QUEUED_SERVICES = ['BridgePostKycHandler', 'HeliusWebhookSyncService', 'AlchemyWebhookManager', 'PushNotificationService'];

/**
 * Every pushed job can be stored and read back, and none carries a service.
 */
function assertQueuedJobsStorable(): int
{
    $count = 0;
    foreach (Queue::pushedJobs() as $pushes) {
        foreach ($pushes as $push) {
            $payload = serialize($push['job']);
            foreach (QUEUED_SERVICES as $service) {
                // A stored object, not a mention in the closure's source code.
                expect(preg_match('/O:\d+:"[^"]*\\\\' . $service . '"/', $payload))->toBe(0, "{$service} is stored in a queued job");
            }
            expect(unserialize($payload))->toBeObject();
            $count++;
        }
    }

    return $count;
}

it('registers addresses and queues only jobs a real queue can store', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->postJson('/api/v1/wallet/addresses', [
        'evm'    => ['address' => '0x' . str_repeat('ab', 20)],
        'solana' => ['address' => 'EfkncjQTojTB6m9DqoyBqizLLwZgLu1uwg3Y3FqE6f7Z'],
    ])->assertCreated();

    expect(assertQueuedJobsStorable())->toBeGreaterThanOrEqual(2);
});

it('queues storable webhook jobs for a smart account', function (): void {
    Queue::fake();
    $user = User::factory()->create();

    $account = SmartAccount::create([
        'user_id'         => $user->id,
        'owner_address'   => '0x' . str_repeat('cd', 20),
        'account_address' => '0x' . str_repeat('ef', 20),
        'network'         => 'polygon',
    ]);
    $account->delete();

    expect(assertQueuedJobsStorable())->toBe(2);
});
