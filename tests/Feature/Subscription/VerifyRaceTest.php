<?php

declare(strict_types=1);

use App\Domain\Subscription\Models\IapSubscription;
use App\Models\User;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
 * Two verifies of one purchase race: both pass the gate, both insert, one
 * hits a unique index. The loser must answer with the stored record, not a
 * conflict. The race is simulated without a second connection: the first
 * insert fails with the database's own duplicate error, and the other
 * request's row appears once our transaction has rolled back.
 */

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    config([
        'subscription.iap.apple.bundle_id' => 'app.zelta',
        'subscription.iap.receipt_pepper'  => 'test-pepper',
    ]);
});

function raceAppleJws(string $originalTransactionId): string
{
    $enc = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');

    return $enc((string) json_encode(['alg' => 'ES256'])) . '.' . $enc((string) json_encode([
        'bundleId'              => 'app.zelta',
        'originalTransactionId' => $originalTransactionId,
        'transactionId'         => $originalTransactionId,
        'productId'             => 'zelta_pro_monthly',
        'currency'              => 'USD',
        'price'                 => 7990,
        'purchaseDate'          => now()->subMinute()->getTimestampMs(),
        'expiresDate'           => now()->addMonth()->getTimestampMs(),
        'inAppOwnershipType'    => 'PURCHASED',
        'environment'           => 'Sandbox',
    ])) . '.' . $enc('sig');
}

/**
 * The first insert of an iap_subscriptions row fails with $error; once that
 * transaction has rolled back, $otherRequest runs (the row the other request
 * committed meanwhile).
 */
function raceOnFirstInsert(PDOException $error, ?Closure $otherRequest = null): void
{
    $state = (object) ['armed' => true, 'pending' => false];

    IapSubscription::creating(static function () use ($state, $error): void {
        if (! $state->armed) {
            return;
        }
        $state->armed = false;
        $state->pending = true;

        throw new QueryException('sqlite', 'insert into "iap_subscriptions"', [], $error);
    });

    Event::listen(TransactionRolledBack::class, static function () use ($state, $otherRequest): void {
        if (! $state->pending) {
            return;
        }
        $state->pending = false;
        if ($otherRequest !== null) {
            $otherRequest();
        }
    });
}

function sqliteUniqueError(): PDOException
{
    return new PDOException('SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: iap_subscriptions.original_transaction_id');
}

it('answers the stored record to the verify that lost the race for the same purchase', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $winnerId = (string) Str::uuid();

    raceOnFirstInsert(sqliteUniqueError(), static function () use ($user, $winnerId): void {
        IapSubscription::query()->create([
            'id'                       => $winnerId,
            'user_id'                  => $user->id,
            'store'                    => 'apple',
            'tier'                     => 'pro',
            'plan'                     => 'pro_monthly',
            'status'                   => 'active',
            'original_transaction_id'  => 'race-tx-00000001',
            'current_period_starts_at' => now()->subMinute(),
            'current_period_ends_at'   => now()->addMonth(),
            'cancel_at_period_end'     => false,
        ]);
    });

    $this->postJson('/api/v1/subscription/iap/verify', [
        'platform'                => 'apple_iap',
        'receipt'                 => raceAppleJws('race-tx-00000001'),
        'original_transaction_id' => 'race-tx-00000001',
    ], ['Idempotency-Key' => 'iap-verify:race-tx-00000001'])
        ->assertOk()
        ->assertJsonPath('data.id', $winnerId)
        ->assertJsonPath('data.plan', 'pro_monthly');

    expect(IapSubscription::query()->count())->toBe(1);
});

it('answers two_stores_active when the other store won the race, and does not keep that answer', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $google = null;

    raceOnFirstInsert(sqliteUniqueError(), static function () use ($user, &$google): void {
        $google = IapSubscription::query()->create([
            'id'                            => (string) Str::uuid(),
            'user_id'                       => $user->id,
            'store'                         => 'google',
            'tier'                          => 'pro',
            'plan'                          => 'pro_monthly',
            'status'                        => 'active',
            'play_subscription_resource_id' => hash('sha256', 'race-google'),
            'current_period_ends_at'        => now()->addMonth(),
            'cancel_at_period_end'          => false,
        ]);
    });

    $request = [
        'platform'                => 'apple_iap',
        'receipt'                 => raceAppleJws('race-tx-00000002'),
        'original_transaction_id' => 'race-tx-00000002',
    ];
    $headers = ['Idempotency-Key' => 'iap-verify:race-tx-00000002'];

    $this->postJson('/api/v1/subscription/iap/verify', $request, $headers)
        ->assertStatus(409)
        ->assertJsonPath('error.conflict.kind', 'two_stores_active')
        ->assertHeaderMissing('X-Idempotency-Skip-Store');
    expect(DB::table('idempotency_keys')->count())->toBe(0);

    // The user ends the Google subscription; the same request now goes through.
    $google?->forceFill(['status' => 'expired'])->save();

    $this->postJson('/api/v1/subscription/iap/verify', $request, $headers)
        ->assertOk()
        ->assertJsonPath('data.source', 'apple_iap');
});

it('does not keep a two_stores_active answer from the gate either', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $google = IapSubscription::query()->create([
        'id'                            => (string) Str::uuid(),
        'user_id'                       => $user->id,
        'store'                         => 'google',
        'tier'                          => 'pro',
        'plan'                          => 'pro_monthly',
        'status'                        => 'active',
        'play_subscription_resource_id' => hash('sha256', 'gate-google'),
        'current_period_ends_at'        => now()->addMonth(),
    ]);
    $request = [
        'platform'                => 'apple_iap',
        'receipt'                 => raceAppleJws('race-tx-00000003'),
        'original_transaction_id' => 'race-tx-00000003',
    ];
    $headers = ['Idempotency-Key' => 'iap-verify:race-tx-00000003'];

    $this->postJson('/api/v1/subscription/iap/verify', $request, $headers)
        ->assertStatus(409)
        ->assertJsonPath('error.conflict.kind', 'two_stores_active');

    $google->forceFill(['status' => 'expired'])->save();

    $this->postJson('/api/v1/subscription/iap/verify', $request, $headers)->assertOk();
});

it('still keeps a different_zelta_user answer, which never changes for a receipt', function (): void {
    $owner = User::factory()->create();
    IapSubscription::query()->create([
        'id'                      => (string) Str::uuid(),
        'user_id'                 => $owner->id,
        'store'                   => 'apple',
        'tier'                    => 'pro',
        'plan'                    => 'pro_monthly',
        'status'                  => 'active',
        'original_transaction_id' => 'race-tx-00000004',
        'current_period_ends_at'  => now()->addMonth(),
    ]);
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    $this->postJson('/api/v1/subscription/iap/verify', [
        'platform'                => 'apple_iap',
        'receipt'                 => raceAppleJws('race-tx-00000004'),
        'original_transaction_id' => 'race-tx-00000004',
    ], ['Idempotency-Key' => 'iap-verify:race-tx-00000004'])
        ->assertStatus(409)
        ->assertJsonPath('error.conflict.kind', 'different_zelta_user');

    expect(DB::table('idempotency_keys')->count())->toBe(1);
});

it('does not take an integrity error other than a duplicate for a race', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $notNull = new class ('SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: iap_subscriptions.tier') extends PDOException {
        /** @var string */
        protected $code = '23000';
    };
    raceOnFirstInsert($notNull);

    $this->withoutExceptionHandling();

    $thrown = null;
    try {
        $this->postJson('/api/v1/subscription/iap/verify', [
            'platform'                => 'apple_iap',
            'receipt'                 => raceAppleJws('race-tx-00000005'),
            'original_transaction_id' => 'race-tx-00000005',
        ], ['Idempotency-Key' => 'iap-verify:race-tx-00000005']);
    } catch (QueryException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(QueryException::class);
});

it('takes a MySQL duplicate entry (1062) for a race', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $mysqlDuplicate = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '7' for key 'uniq_iap_active_per_user'");
    $mysqlDuplicate->errorInfo = ['23000', 1062, "Duplicate entry '7' for key 'uniq_iap_active_per_user'"];
    raceOnFirstInsert($mysqlDuplicate);

    // Nothing else is live: the retry stores the subscription.
    $this->postJson('/api/v1/subscription/iap/verify', [
        'platform'                => 'apple_iap',
        'receipt'                 => raceAppleJws('race-tx-00000006'),
        'original_transaction_id' => 'race-tx-00000006',
    ], ['Idempotency-Key' => 'iap-verify:race-tx-00000006'])->assertOk();

    expect(IapSubscription::query()->count())->toBe(1);
});
