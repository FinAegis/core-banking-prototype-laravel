<?php

declare(strict_types=1);

use App\Domain\Subscription\Iap\GooglePlayApi;
use App\Domain\Subscription\Iap\IapStoreUnavailableException;
use App\Domain\Subscription\Iap\IapVerificationException;
use App\Domain\Subscription\Models\IapSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeGooglePlay;

/*
 * A Google outage is not a rejected purchase. It must answer 503, which the
 * idempotency layer never stores, so the app's retry with the same key works
 * once Google answers again.
 */

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    config([
        'subscription.iap.google.package_name'         => 'app.zelta',
        'subscription.iap.google.webhook_audience'     => '',
        'subscription.iap.google.service_account_path' => null,
        'subscription.iap.google.service_account_json' => null,
        'subscription.iap.receipt_pepper'              => 'test-pepper',
    ]);
});

function outageApi(): GooglePlayApi
{
    return new class () extends GooglePlayApi {
        protected function fetchAccessToken(): string
        {
            return 'test-access-token';
        }
    };
}

it('treats a Google 5xx, a 429 and a dropped connection as an outage', function (callable $answer): void {
    Http::fake(['androidpublisher.googleapis.com/*' => $answer]);

    expect(fn () => outageApi()->subscriptionV2('app.zelta', 'token-x'))
        ->toThrow(IapStoreUnavailableException::class);
})->with([
    '503'        => [fn () => Http::response('down', 503)],
    '500'        => [fn () => Http::response('oops', 500)],
    '429'        => [fn () => Http::response('slow down', 429)],
    'connection' => [fn () => throw new ConnectionException('timed out')],
]);

it('treats a Google 4xx other than 429 as a rejected purchase', function (int $status): void {
    Http::fake(['androidpublisher.googleapis.com/*' => Http::response('no', $status)]);

    expect(fn () => outageApi()->subscriptionV2('app.zelta', 'token-x'))
        ->toThrow(IapVerificationException::class);
})->with(['400' => [400], '404' => [404], '410' => [410]]);

it('treats a failed sign-in to Google as an outage', function (): void {
    config(['subscription.iap.google.service_account_json' => '{"type":"service_account"}']);

    expect(fn () => (new GooglePlayApi())->subscriptionV2('app.zelta', 'token-x'))
        ->toThrow(IapStoreUnavailableException::class);
});

it('answers 503 during a Google outage, stores nothing, and lets the same key work later', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $request = ['platform' => 'google_play', 'receipt' => 'token-outage'];
    $headers = ['Idempotency-Key' => 'iap-verify:GPA.0000-outage'];

    // Google is down for the first call and back for the second.
    $calls = 0;
    FakeGooglePlay::answer(['token-outage' => function () use (&$calls): array {
        if (++$calls === 1) {
            throw new IapStoreUnavailableException('Google answered 503');
        }

        return FakeGooglePlay::v2('monthly');
    }]);
    $this->postJson('/api/v1/subscription/iap/verify', $request, $headers)
        ->assertStatus(503)
        ->assertJsonPath('error.code', 'SERVICE_UNAVAILABLE');

    expect(DB::table('idempotency_keys')->count())->toBe(0)
        ->and(IapSubscription::query()->count())->toBe(0);

    $this->postJson('/api/v1/subscription/iap/verify', $request, $headers)
        ->assertOk()
        ->assertJsonPath('data.plan', 'pro_monthly');
});
