<?php

declare(strict_types=1);

use App\Domain\CardIssuance\Events\Broadcast\CardOnboardingUpdated;
use App\Domain\CardIssuance\Models\CardFundingAccount;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'cache.default'                                => 'array',
        'cardissuance.issuers.lepo.base_url'           => 'https://lepo.test/api/v2',
        'cardissuance.issuers.lepo.api_key'            => 'test-key',
        'cardissuance.providers.enabled'               => 'lepo',
        'cardissuance.providers.lepo_deposit_networks' => 'arbitrum,polygon',
    ]);
    Event::fake([CardOnboardingUpdated::class]);
});

/**
 * @param  array<string, mixed>  $data
 */
function sweepCardholder(string $status, string $lepoUserId, array $data = []): Cardholder
{
    $cardholder = new Cardholder();
    $cardholder->forceFill([
        'user_id'    => User::factory()->create()->id, 'provider' => 'lepo', 'first_name' => 'Ada', 'last_name' => 'Lovelace',
        'kyc_status' => $status, 'issuer_cardholder_id' => $lepoUserId, 'verification_data' => ['questionnaire' => [], ...$data],
    ]);
    $cardholder->save();

    return $cardholder;
}

/**
 * @return array<string, GuzzleHttp\Promise\PromiseInterface>
 */
function sweepApprovalFakes(string $lepoUserId): array
{
    return [
        "lepo.test/api/v2/users/{$lepoUserId}/kyc/detailed-status"      => Http::response(['lepoFinanceKycApproved' => true, 'cardIssuerKycApproved' => true, 'interlace' => ['status' => 'approved', 'approved' => true]]),
        "lepo.test/api/v2/users/create-interlace-account/{$lepoUserId}" => Http::response(['success' => true, 'interlaceAccountId' => 'ia-' . $lepoUserId]),
        "lepo.test/api/v2/users/{$lepoUserId}/crypto-addresses"         => Http::response(['addresses' => [['address' => '0x' . $lepoUserId, 'currency' => 'USDC', 'network' => 'ARBITRUM', 'isActive' => true]]]),
    ];
}

it('finishes an approval that no webhook brought', function (): void {
    Http::fake(sweepApprovalFakes('1670'));
    $cardholder = sweepCardholder('in_review', '1670');

    $this->artisan('cards:lepo-sync-onboarding')->assertSuccessful();

    $account = CardFundingAccount::query()->where('cardholder_id', $cardholder->id)->firstOrFail();
    expect($cardholder->fresh()?->kyc_status)->toBe('verified')
        ->and($account->status)->toBe('active')
        ->and($account->depositAddresses()->where('is_active', true)->count())->toBe(1);
    Event::assertDispatched(CardOnboardingUpdated::class, fn (CardOnboardingUpdated $e): bool => $e->step === 'ready' && $e->userId === (int) $cardholder->user_id);
});

it('reads a cardholder who was sent to the identity-check page', function (): void {
    Http::fake(sweepApprovalFakes('1671'));
    $cardholder = sweepCardholder('pending', '1671', ['kyc_started_at' => now()->subMinutes(5)->toIso8601String()]);

    $this->artisan('cards:lepo-sync-onboarding')->assertSuccessful();

    expect($cardholder->fresh()?->kyc_status)->toBe('verified');
});

it('opens the missing funding account of a verified cardholder', function (): void {
    Http::fake(sweepApprovalFakes('1672'));
    $cardholder = sweepCardholder('verified', '1672');

    $this->artisan('cards:lepo-sync-onboarding')->assertSuccessful();

    expect(CardFundingAccount::query()->where('cardholder_id', $cardholder->id)->value('status'))->toBe('active');
});

it('leaves alone cardholders with nothing to wait for', function (): void {
    Http::fake();
    sweepCardholder('pending', '1673');
    sweepCardholder('rejected', '1674');
    $ready = sweepCardholder('verified', '1675');
    $account = CardFundingAccount::create(['user_id' => $ready->user_id, 'cardholder_id' => $ready->id, 'provider' => 'lepo', 'status' => 'active']);
    $account->depositAddresses()->create(['provider' => 'lepo', 'network' => 'arbitrum', 'asset' => 'USDC', 'address' => '0xready', 'is_active' => true]);
    $old = sweepCardholder('in_review', '1676');
    $old->forceFill(['created_at' => now()->subDays(31)])->save();

    $this->artisan('cards:lepo-sync-onboarding')->assertSuccessful();

    Http::assertNothingSent();
});

it('goes on with the next cardholder when Lepo fails for one', function (): void {
    Http::fake([
        'lepo.test/api/v2/users/1677/*' => Http::response(['success' => false, 'errorCode' => 'INTERNAL_ERROR'], 500),
        ...sweepApprovalFakes('1678'),
    ]);
    $failing = sweepCardholder('in_review', '1677');
    $next = sweepCardholder('in_review', '1678');

    $this->artisan('cards:lepo-sync-onboarding')->assertSuccessful();

    expect($failing->fresh()?->kyc_status)->toBe('in_review')
        ->and($next->fresh()?->kyc_status)->toBe('verified');
});

it('does nothing while Lepo cards are off', function (): void {
    config(['cardissuance.providers.enabled' => '']);
    Http::fake();
    sweepCardholder('in_review', '1679');

    $this->artisan('cards:lepo-sync-onboarding')->assertSuccessful();

    Http::assertNothingSent();
});

it('sends only reads and the account opening to Lepo', function (): void {
    Http::fake(sweepApprovalFakes('1680'));
    sweepCardholder('in_review', '1680');

    $this->artisan('cards:lepo-sync-onboarding')->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' || str_contains($request->url(), 'create-interlace-account'));
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && ! str_contains($request->url(), 'create-interlace-account'));
});
