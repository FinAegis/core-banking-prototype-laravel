<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Subscription;

use App\Domain\Subscription\Models\IapSubscription;
use App\Domain\Subscription\Models\IapSubscriptionEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\MultiConnection\MultiConnectionTestCase;

// The unique key (aggregate_uuid, aggregate_version) refuses the second of two
// equal versions, and the store notification behind it would be lost.
it('gives two writers of one subscription consecutive event versions', function (): void {
    /** @var MultiConnectionTestCase $this */
    $subscription = IapSubscription::query()->create([
        'id'                      => (string) Str::uuid(),
        'user_id'                 => User::factory()->createOne()->id,
        'store'                   => 'apple',
        'tier'                    => 'pro',
        'plan'                    => 'pro_monthly',
        'status'                  => 'active',
        'original_transaction_id' => 'mc-event-version',
        'current_period_ends_at'  => now()->addMonth(),
    ]);
    $second = fn () => DB::transaction(fn () => IapSubscriptionEvent::record($subscription, 'Second', []));

    // The subscription has no event yet, so there is no event row to lock.
    DB::beginTransaction();
    IapSubscriptionEvent::record($subscription, 'First', []);
    $waited = $this->competeWith($second);
    DB::commit();
    $second();

    expect($waited)->not->toBeNull()
        ->and(IapSubscriptionEvent::query()->orderBy('aggregate_version')->pluck('aggregate_version', 'event_class')->all())
        ->toBe(['First' => 1, 'Second' => 2]);
});
