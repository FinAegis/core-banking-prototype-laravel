<?php

declare(strict_types=1);

use App\Domain\CardIssuance\Events\Broadcast\CardOnboardingUpdated;
use App\Domain\CardIssuance\Models\CardFundingAccount;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Providers\Lepo\LepoCardholderForm;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    config([
        'cardissuance.issuers.lepo.base_url'           => 'https://lepo.test/api/v2',
        'cardissuance.issuers.lepo.api_key'            => 'test-key',
        'cardissuance.providers.enabled'               => 'lepo,fincard',
        'cardissuance.providers.default'               => 'lepo',
        'cardissuance.providers.lepo_pilot_only'       => true,
        'cardissuance.providers.lepo_deposit_networks' => 'arbitrum,polygon',
    ]);
    Cache::put(LepoCardholderForm::OCCUPATIONS_CACHE_KEY, [['value' => '15-1252', 'label' => 'Software Developers']], 3600);
});

function pilotUser(): User
{
    $user = User::factory()->create();
    config(['cardissuance.providers.lepo_pilot_users' => $user->uuid]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    return $user;
}

/**
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function cardholderPayload(array $overrides = []): array
{
    return array_merge([
        'first_name'      => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com', 'phone' => '+37060000000',
        'country'         => 'LT', 'nationality' => 'LT', 'occupation' => '15-1252', 'annual_salary' => '30001-50000',
        'account_purpose' => 'Everyday spending', 'expected_monthly_volume' => '1001-5000', 'document_issue_date' => '2020-05-01',
    ], $overrides);
}

function endpointCardholder(User $user, string $status, string $provider = 'lepo'): Cardholder
{
    $cardholder = new Cardholder();
    $cardholder->forceFill([
        'user_id'    => $user->id, 'provider' => $provider, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
        'kyc_status' => $status, 'issuer_cardholder_id' => '12345', 'verification_data' => ['questionnaire' => ['occupation' => '15-1252', 'annualSalary' => '30001-50000']],
    ]);
    $cardholder->save();

    return $cardholder;
}

it('reports cards as not available outside the pilot', function (): void {
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    $this->getJson('/api/v1/cards/onboarding')
        ->assertOk()
        ->assertJsonPath('data.available', false)
        ->assertJsonPath('data.reason', 'not_available');
});

it('refuses onboarding outside the pilot', function (): void {
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);
    Http::fake();

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/cards/cardholder', cardholderPayload())
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'ERR_CARDS_022');
    Http::assertNothingSent();
});

it('describes the first onboarding step to a pilot user', function (): void {
    $user = pilotUser();
    $user->forceFill(['name' => 'Ada Lovelace', 'email' => 'ada@example.com'])->save();
    Http::fake();

    $response = $this->getJson('/api/v1/cards/onboarding')
        ->assertOk()
        ->assertJsonPath('data.available', true)
        ->assertJsonPath('data.provider', 'lepo')
        ->assertJsonPath('data.step', 'cardholder')
        ->assertJsonPath('data.kyc_method', 'hosted_url')
        ->assertJsonPath('data.deposit_networks', [
            ['network' => 'arbitrum', 'asset' => 'USDC', 'default' => true],
            ['network' => 'polygon', 'asset' => 'USDC', 'default' => false],
        ])
        ->assertJsonPath('data.form.prefill', ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com'])
        ->assertJsonPath('data.form.options.occupation', [['value' => '15-1252', 'label' => 'Software Developers']])
        ->assertJsonPath('data.form.options.annual_salary.0', ['value' => '0-10000', 'label' => 'Up to $10,000'])
        ->assertJsonPath('data.form.options.annual_salary.7', ['value' => '250001+', 'label' => 'More than $250,000'])
        ->assertJsonPath('data.form.options.expected_monthly_volume.1', ['value' => '1001-5000', 'label' => '$1,001 to $5,000']);

    $fields = collect($response->json('data.form.fields'));
    // Lepo's user needs only the email and names; the issuer takes the other
    // details from the identity check. The phone is for the card itself, and
    // the country and nationality for our own US rule.
    expect($fields->pluck('name')->all())->toBe([
        'first_name', 'last_name', 'email', 'phone', 'country', 'nationality',
        'occupation', 'annual_salary', 'account_purpose', 'expected_monthly_volume', 'document_issue_date',
    ])
        ->and($fields->firstWhere('name', 'phone'))->toMatchArray(['type' => 'phone', 'required' => true, 'format' => 'e164'])
        ->and($fields->firstWhere('name', 'country'))->toMatchArray(['type' => 'country', 'required' => true, 'excluded' => ['US']])
        ->and($fields->firstWhere('name', 'nationality'))->toMatchArray(['type' => 'country', 'required' => true, 'excluded' => ['US']])
        ->and($fields->firstWhere('name', 'occupation'))->toMatchArray(['type' => 'select', 'required' => true]);
    Http::assertNothingSent();
});

it('offers only the questionnaire to a cardholder before the identity check', function (): void {
    $user = pilotUser();
    endpointCardholder($user, 'pending');

    $response = $this->getJson('/api/v1/cards/onboarding')
        ->assertJsonPath('data.step', 'kyc')
        ->assertJsonPath('data.form.prefill', ['occupation' => '15-1252', 'annual_salary' => '30001-50000']);

    expect(collect($response->json('data.form.fields'))->pluck('name')->all())
        ->toBe(['occupation', 'annual_salary', 'account_purpose', 'expected_monthly_volume', 'document_issue_date']);
});

it('tells the app the identity check was sent before Lepo decides', function (): void {
    $user = pilotUser();
    $cardholder = endpointCardholder($user, 'pending');

    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.step', 'kyc')->assertJsonPath('data.kyc_submitted', false);

    $cardholder->forceFill(['verification_data' => [...($cardholder->verification_data ?? []), 'kyc_submitted_at' => now()->toIso8601String()]])->save();

    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.step', 'kyc')->assertJsonPath('data.kyc_submitted', true);
});

it('hides the form once the identity check is submitted', function (): void {
    $user = pilotUser();
    endpointCardholder($user, 'in_review');

    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.step', 'kyc_review')->assertJsonMissingPath('data.form');
});

it('accepts corrected answers without the personal details', function (): void {
    $user = pilotUser();
    $cardholder = endpointCardholder($user, 'action_required');
    Http::fake();

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/cards/cardholder', [
            'occupation'              => '15-1252', 'annual_salary' => '50001-75000', 'account_purpose' => 'Travel',
            'expected_monthly_volume' => '5001-15000', 'document_issue_date' => '2021-03-04',
        ])
        ->assertOk()
        ->assertJsonPath('data.kyc_status', 'action_required');

    expect($cardholder->fresh()?->verification_data['questionnaire'] ?? null)->toBe([
        'occupation'            => '15-1252', 'annualSalary' => '50001-75000', 'accountPurpose' => 'Travel',
        'expectedMonthlyVolume' => '5001-15000', 'documentIssueDate' => '2021-03-04',
    ]);
    Http::assertNothingSent();
});

it('rejects answers that are not on the offered lists', function (): void {
    pilotUser();

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/cards/cardholder', cardholderPayload(['occupation' => 'astronaut', 'account_purpose' => 'anything']))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['occupation', 'account_purpose']);
});

it('reads the occupation list from Lepo once and keeps it', function (): void {
    pilotUser();
    Cache::forget(LepoCardholderForm::OCCUPATIONS_CACHE_KEY);
    Http::fake(['lepo.test/api/v2/users/occupation-codes' => Http::response([
        ['value' => '29-1141', 'title' => 'Registered Nurses', 'majorGroup' => 'Healthcare'],
        ['value' => '', 'title' => 'Broken row'],
    ])]);

    $this->getJson('/api/v1/cards/onboarding')
        ->assertJsonPath('data.form.options.occupation', [['value' => '29-1141', 'label' => 'Registered Nurses']]);
    $this->getJson('/api/v1/cards/onboarding')->assertOk();

    Http::assertSentCount(1);
});

it('still shows the form when Lepo cannot list occupations', function (): void {
    pilotUser();
    Cache::forget(LepoCardholderForm::OCCUPATIONS_CACHE_KEY);
    Http::fake(['lepo.test/api/v2/users/occupation-codes' => Http::response(['message' => 'down'], 500)]);

    $response = $this->getJson('/api/v1/cards/onboarding')->assertOk()->assertJsonPath('data.form.options.occupation', []);

    expect(collect($response->json('data.form.fields'))->firstWhere('name', 'occupation'))->toMatchArray(['type' => 'text']);
});

it('creates a lepo cardholder for a pilot user', function (): void {
    $user = pilotUser();
    Http::fake(['lepo.test/api/v2/users' => Http::response(['id' => 12345], 201)]);

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/cards/cardholder', cardholderPayload())
        ->assertCreated()
        ->assertJsonPath('data.provider', 'lepo')
        ->assertJsonPath('data.kyc_status', 'pending');

    $cardholder = Cardholder::query()->where('user_id', $user->id)->firstOrFail();
    expect($cardholder->phone)->toBe('+37060000000')->and($cardholder->shipping_country)->toBe('LT')
        ->and($cardholder->shipping_address_line1)->toBeNull()->and($cardholder->shipping_city)->toBeNull()->and($cardholder->shipping_postal_code)->toBeNull()
        ->and($cardholder->verification_data['nationality'] ?? null)->toBe('LT')
        ->and($cardholder->verification_data)->not->toHaveKey('date_of_birth');
});

it('sends Lepo only the email, the names, our user id, the phone and the country when it creates the user', function (): void {
    $user = pilotUser();
    Http::fake(['lepo.test/api/v2/users' => Http::response(['id' => 12345], 201)]);

    // An older app may still send the longer form; those fields are ignored.
    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/cards/cardholder', cardholderPayload(['birthday' => '1990-01-01', 'address' => 'Gedimino 1', 'city' => 'Vilnius', 'zip_code' => '01103']))
        ->assertCreated();

    Http::assertSent(fn (Illuminate\Http\Client\Request $r): bool => str_ends_with($r->url(), '/users') && $r->method() === 'POST'
        && array_keys($r->data()) === ['email', 'firstName', 'lastName', 'externalUserId', 'phone', 'country']
        && $r['externalUserId'] === $user->uuid && $r['phone'] === '+37060000000' && $r['country'] === 'LT');
    expect(Cardholder::query()->where('user_id', $user->id)->firstOrFail()->shipping_address_line1)->toBeNull();
});

it('refuses US nationals and US residents', function (array $override): void {
    pilotUser();
    Http::fake();

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/cards/cardholder', cardholderPayload($override))
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_CARDS_023');
    Http::assertNothingSent();
})->with([
    'nationality' => [['nationality' => 'US']],
    'residence'   => [['country' => 'US']],
]);

it('validates the cardholder form', function (): void {
    pilotUser();

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/cards/cardholder', cardholderPayload(['phone' => '060000000', 'country' => 'LTU']))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['phone', 'country'])
        ->assertJsonMissingValidationErrors(['birthday', 'address', 'city', 'zip_code']);
});

it('keeps the phone, the country and the answers of a cardholder who gave the longer form, but no birth date or address', function (): void {
    $user = pilotUser();
    $cardholder = endpointCardholder($user, 'pending');
    $cardholder->forceFill([
        'phone'             => '+37060000000', 'shipping_address_line1' => 'Gedimino 1', 'shipping_city' => 'Vilnius', 'shipping_postal_code' => '01103', 'shipping_country' => 'LT',
        'verification_data' => ['date_of_birth' => '1990-01-01', 'nationality' => 'LT', 'questionnaire' => ['occupation' => '15-1252']],
    ])->save();
    Http::fake();

    $this->getJson('/api/v1/cards/onboarding')->assertOk()->assertJsonPath('data.step', 'kyc');
    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/cards/cardholder', ['occupation' => '15-1252', 'annual_salary' => '30001-50000', 'account_purpose' => 'Travel',
            'expected_monthly_volume'                        => '1001-5000', 'document_issue_date' => '2020-05-01'])
        ->assertOk();

    $cardholder->refresh();
    expect($cardholder->shipping_address_line1)->toBeNull()->and($cardholder->shipping_city)->toBeNull()->and($cardholder->shipping_postal_code)->toBeNull()
        ->and($cardholder->phone)->toBe('+37060000000')->and($cardholder->shipping_country)->toBe('LT')
        ->and($cardholder->verification_data)->not->toHaveKey('date_of_birth')
        ->and($cardholder->verification_data['nationality'] ?? null)->toBe('LT')
        ->and($cardholder->verification_data['questionnaire']['accountPurpose'] ?? null)->toBe('Travel');
});

it('starts the identity check on a hosted page', function (): void {
    $user = pilotUser();
    $cardholder = endpointCardholder($user, 'pending');
    Http::fake();

    $response = $this->postJson('/api/v1/cards/kyc/session')
        ->assertOk()
        ->assertJsonPath('data.method', 'hosted_url')
        ->assertJsonMissingPath('data.token');

    expect((string) $response->json('data.url'))->toContain('/cards/kyc/' . $cardholder->id)->toContain('signature=')
        ->and($response->json('data.expires_at'))->toBeString();
});

it('starts the identity check in the SumSub SDK when configured', function (): void {
    config(['cardissuance.providers.lepo_kyc_method' => 'sumsub_sdk']);
    $user = pilotUser();
    endpointCardholder($user, 'pending');
    Http::fake(['lepo.test/api/v2/users/12345/kyc/sumsub-access-token' => Http::response(['success' => true, 'token' => 'sdk-token'])]);

    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.kyc_method', 'sumsub_sdk');
    $this->postJson('/api/v1/cards/kyc/session')
        ->assertOk()
        ->assertJsonPath('data.method', 'sumsub_sdk')
        ->assertJsonPath('data.token', 'sdk-token');
});

it('asks for the cardholder before the identity check', function (): void {
    pilotUser();

    $this->postJson('/api/v1/cards/kyc/session')->assertStatus(409)->assertJsonPath('error.code', 'ERR_CARDS_024');
});

it('shows the funding account after verification', function (): void {
    $user = pilotUser();
    $cardholder = endpointCardholder($user, 'verified');
    $account = CardFundingAccount::create(['user_id' => $user->id, 'cardholder_id' => $cardholder->id, 'provider' => 'lepo', 'status' => 'active']);
    $account->depositAddresses()->create(['provider' => 'lepo', 'network' => 'arbitrum', 'asset' => 'USDC', 'address' => '0xarb', 'is_active' => true]);

    $this->getJson('/api/v1/cards/account')
        ->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.deposit_addresses.0', ['network' => 'arbitrum', 'asset' => 'USDC', 'address' => '0xarb', 'default' => true]);

    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.step', 'ready');
});

it('refuses the funding account before verification', function (): void {
    $user = pilotUser();
    endpointCardholder($user, 'in_review');

    $this->getJson('/api/v1/cards/account')->assertStatus(409)->assertJsonPath('error.code', 'ERR_CARDS_024');
    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.step', 'kyc_review');
});

it('keeps FinCard users on the FinCard flow', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    endpointCardholder($user, 'verified', 'fincard');

    // FinCard's own onboarding refuses a user who already has a cardholder.
    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('error.code', 'ERR_CARDS_009');
});

it('shows only the configured deposit networks', function (): void {
    config(['cardissuance.providers.lepo_deposit_networks' => 'arbitrum']);
    $user = pilotUser();
    $cardholder = endpointCardholder($user, 'verified');
    $account = CardFundingAccount::create(['user_id' => $user->id, 'cardholder_id' => $cardholder->id, 'provider' => 'lepo', 'status' => 'active']);
    $account->depositAddresses()->create(['provider' => 'lepo', 'network' => 'arbitrum', 'asset' => 'USDC', 'address' => '0xarb', 'is_active' => true]);
    $account->depositAddresses()->create(['provider' => 'lepo', 'network' => 'polygon', 'asset' => 'USDC', 'address' => '0xpol', 'is_active' => true]);

    $this->getJson('/api/v1/cards/account')->assertOk()->assertJsonCount(1, 'data.deposit_addresses');
});

it('ignores cardholders of other providers', function (): void {
    $user = pilotUser();
    $legacy = new Cardholder();
    $legacy->forceFill(['user_id' => $user->id, 'first_name' => 'Old', 'last_name' => 'Row', 'kyc_status' => 'verified']);
    $legacy->save();

    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.step', 'cardholder');
});

it('rejects questionnaire answers Lepo does not accept', function (): void {
    pilotUser();

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/cards/cardholder', cardholderPayload(['annual_salary' => '30000-60000', 'expected_monthly_volume' => 'lots']))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['annual_salary', 'expected_monthly_volume']);
});

it('lets a cardholder correct the answers before the identity check', function (): void {
    $user = pilotUser();
    $cardholder = endpointCardholder($user, 'pending');
    Http::fake();

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/cards/cardholder', cardholderPayload(['annual_salary' => '50001-75000']))
        ->assertOk()
        ->assertJsonPath('data.cardholder_id', $cardholder->id);

    expect($cardholder->fresh()?->verification_data['questionnaire']['annualSalary'] ?? null)->toBe('50001-75000');
    Http::assertNothingSent();
});

it('limits names to the 50 characters Lepo accepts', function (): void {
    pilotUser();

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/cards/cardholder', cardholderPayload(['first_name' => str_repeat('A', 51)]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['first_name']);
});

it('shows the card fees at every onboarding step', function (?string $status, string $step): void {
    $user = pilotUser();
    if ($status !== null) {
        endpointCardholder($user, $status);
    }

    $this->getJson('/api/v1/cards/onboarding')
        ->assertOk()
        ->assertJsonPath('data.step', $step)
        ->assertJsonPath('data.card_fees', ['issuance_fee_cents' => 100, 'monthly_fee_cents' => 100, 'topup_fee_percent' => '1.5', 'zelta_card_price_cents' => 0, 'zelta_topup_fee_percent' => '0']);
})->with([
    'cardholder'          => [null, 'cardholder'],
    'kyc'                 => ['pending', 'kyc'],
    'kyc_review'          => ['in_review', 'kyc_review'],
    'kyc_action_required' => ['action_required', 'kyc_action_required'],
    'kyc_rejected'        => ['rejected', 'kyc_rejected'],
    'funding_pending'     => ['verified', 'funding_pending'],
]);

it('writes the top-up fee as a percentage', function (string $fraction, string $percent): void {
    pilotUser();
    config(['cardissuance.issuers.lepo.fees.topup_fee_fraction' => $fraction]);

    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.card_fees.topup_fee_percent', $percent);
})->with([['0.015', '1.5'], ['0.0150', '1.5'], ['0.02', '2'], ['0', '0'], ['0.0125', '1.25']]);

it('sends null card fees when there is no fee data, never a partial object', function (array $fees): void {
    pilotUser();
    config(['cardissuance.issuers.lepo.fees' => $fees]);

    $response = $this->getJson('/api/v1/cards/onboarding')->assertOk()->assertJsonPath('data.card_fees', null);
    expect(array_key_exists('card_fees', (array) $response->json('data')))->toBeTrue();
})->with([
    'no config'       => [[]],
    'missing monthly' => [['issuance_fee_cents' => 100, 'topup_fee_fraction' => '0.015']],
    'not a number'    => [['issuance_fee_cents' => 100, 'monthly_fee_cents' => 100, 'topup_fee_fraction' => 'abc']],
]);

it('includes the card fees key when cards are not available', function (): void {
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    $response = $this->getJson('/api/v1/cards/onboarding')->assertOk()->assertJsonPath('data.available', false);
    expect(array_key_exists('card_fees', (array) $response->json('data')))->toBeTrue()
        ->and($response->json('data.card_fees'))->toBeNull();
});

/**
 * The array cache keeps the 30-second limit apart from other tests (CI runs
 * on Redis), so the occupation list is put into it again.
 */
function useLepoPageWithArrayCache(): void
{
    config(['cardissuance.providers.lepo_kyc_page' => 'lepo', 'cache.default' => 'array']);
    Cache::put(LepoCardholderForm::OCCUPATIONS_CACHE_KEY, [['value' => '15-1252', 'label' => 'Software Developers']], 3600);
}

/**
 * A cardholder waiting on Lepo's hosted identity-check page: the link was
 * handed out, the answer has not come.
 */
function waitingOnLepoPage(User $user): Cardholder
{
    useLepoPageWithArrayCache();
    $cardholder = endpointCardholder($user, 'pending');
    $cardholder->forceFill(['verification_data' => [...($cardholder->verification_data ?? []), 'kyc_started_at' => now()->toIso8601String()]])->save();

    return $cardholder;
}

it('reads the identity-check status from Lepo while the app waits on Lepo\'s page', function (): void {
    $user = pilotUser();
    waitingOnLepoPage($user);
    Http::fake([
        'lepo.test/api/v2/users/12345/kyc/detailed-status' => Http::response(['lepoFinanceKycApproved' => false, 'cardIssuerKycApproved' => false, 'interlace' => ['status' => 'submitted']]),
    ]);

    $this->getJson('/api/v1/cards/onboarding')->assertOk()->assertJsonPath('data.step', 'kyc_review');
});

it('reads the status from Lepo at most once every 30 seconds', function (): void {
    $user = pilotUser();
    waitingOnLepoPage($user);
    Http::fake([
        'lepo.test/api/v2/users/12345/kyc/detailed-status' => Http::response(['lepoFinanceKycApproved' => false, 'cardIssuerKycApproved' => false, 'interlace' => ['status' => 'not_started']]),
        'lepo.test/api/v2/users/12345'                     => Http::response(['id' => 12345, 'kycStatus' => 'INITIATED']),
    ]);

    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.step', 'kyc');
    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.step', 'kyc');
    Http::assertSentCount(2);

    $this->travel(31)->seconds();
    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.step', 'kyc');
    Http::assertSentCount(4);
});

it('does not take a pending answer from Lepo as a submitted check', function (): void {
    $user = pilotUser();
    waitingOnLepoPage($user);
    Http::fake([
        'lepo.test/api/v2/users/12345/kyc/detailed-status' => Http::response(['lepoFinanceKycApproved' => false, 'cardIssuerKycApproved' => false, 'interlace' => ['status' => 'pending']]),
        'lepo.test/api/v2/users/12345'                     => Http::response(['id' => 12345, 'kycStatus' => 'PENDING']),
    ]);

    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.step', 'kyc');
});

it('shows the decision Lepo already made while the app waits', function (): void {
    $user = pilotUser();
    waitingOnLepoPage($user);
    Http::fake([
        'lepo.test/api/v2/users/12345/kyc/detailed-status' => Http::response(['lepoFinanceKycApproved' => true, 'cardIssuerKycApproved' => false, 'interlace' => ['status' => 'action_required', 'requiredAction' => 'RESUBMIT_DOCUMENTS']]),
    ]);

    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.step', 'kyc_action_required');
});

it('keeps the step when Lepo cannot be read', function (): void {
    $user = pilotUser();
    waitingOnLepoPage($user);
    Http::fake(['lepo.test/*' => Http::response(['success' => false, 'errorCode' => 'INTERNAL_ERROR'], 500)]);

    $this->getJson('/api/v1/cards/onboarding')->assertOk()->assertJsonPath('data.step', 'kyc');
});

it('does not read Lepo before the identity-check link was handed out', function (): void {
    $user = pilotUser();
    useLepoPageWithArrayCache();
    endpointCardholder($user, 'pending');
    Http::fake();

    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.step', 'kyc');
    Http::assertNothingSent();
});

it('does not read Lepo while our own identity-check page is used', function (): void {
    $user = pilotUser();
    waitingOnLepoPage($user);
    config(['cardissuance.providers.lepo_kyc_page' => 'ours']);
    Http::fake();

    $this->getJson('/api/v1/cards/onboarding')->assertJsonPath('data.step', 'kyc');
    Http::assertNothingSent();
});

/**
 * Lepo answers for an approval: the decision, the funding account and the
 * deposit addresses.
 *
 * @return array<string, GuzzleHttp\Promise\PromiseInterface>
 */
function lepoApprovalFakes(): array
{
    return [
        'lepo.test/api/v2/users/12345/kyc/detailed-status'      => Http::response(['lepoFinanceKycApproved' => true, 'bankKycApproved' => true, 'cardIssuerKycApproved' => true, 'interlace' => ['status' => 'approved', 'approved' => true]]),
        'lepo.test/api/v2/users/create-interlace-account/12345' => Http::response(['success' => true, 'interlaceAccountId' => 'ia-1']),
        'lepo.test/api/v2/users/12345/crypto-addresses'         => Http::response(['userId' => 12345, 'addresses' => [['address' => '0xarb', 'currency' => 'USDC', 'network' => 'ARBITRUM', 'isActive' => true]]]),
    ];
}

it('opens the funding account when Lepo approved the check while the app waits', function (): void {
    Event::fake([CardOnboardingUpdated::class]);
    $user = pilotUser();
    $cardholder = waitingOnLepoPage($user);
    Http::fake(lepoApprovalFakes());

    $this->getJson('/api/v1/cards/onboarding')->assertOk()->assertJsonPath('data.step', 'ready');

    $account = CardFundingAccount::query()->where('cardholder_id', $cardholder->id)->firstOrFail();
    expect($cardholder->fresh()?->kyc_status)->toBe('verified')
        ->and($account->status)->toBe('active')
        ->and($account->depositAddresses()->pluck('address')->all())->toBe(['0xarb']);
    Event::assertDispatchedTimes(CardOnboardingUpdated::class, 1);
    Event::assertDispatched(CardOnboardingUpdated::class, fn (CardOnboardingUpdated $e): bool => $e->step === 'ready' && $e->userId === (int) $user->id);
});

it('reads Lepo while the check is in review', function (): void {
    $user = pilotUser();
    useLepoPageWithArrayCache();
    endpointCardholder($user, 'in_review');
    Http::fake(lepoApprovalFakes());

    $this->getJson('/api/v1/cards/onboarding')->assertOk()->assertJsonPath('data.step', 'ready');
});

it('finishes the funding account of a verified cardholder that has none', function (): void {
    $user = pilotUser();
    useLepoPageWithArrayCache();
    endpointCardholder($user, 'verified');
    Http::fake(lepoApprovalFakes());

    $this->getJson('/api/v1/cards/onboarding')->assertOk()->assertJsonPath('data.step', 'ready');
});

it('keeps the funding step when Lepo cannot be read', function (): void {
    $user = pilotUser();
    useLepoPageWithArrayCache();
    endpointCardholder($user, 'verified');
    Http::fake(['lepo.test/*' => Http::response(['success' => false, 'errorCode' => 'INTERNAL_ERROR'], 500)]);

    $this->getJson('/api/v1/cards/onboarding')->assertOk()->assertJsonPath('data.step', 'funding_pending');
});

it('does not read Lepo again for a cardholder that is ready', function (): void {
    $user = pilotUser();
    useLepoPageWithArrayCache();
    $cardholder = endpointCardholder($user, 'verified');
    $account = CardFundingAccount::create(['user_id' => $user->id, 'cardholder_id' => $cardholder->id, 'provider' => 'lepo', 'status' => 'active']);
    $account->depositAddresses()->create(['provider' => 'lepo', 'network' => 'arbitrum', 'asset' => 'USDC', 'address' => '0xarb', 'is_active' => true]);
    Http::fake();

    $this->getJson('/api/v1/cards/onboarding')->assertOk()->assertJsonPath('data.step', 'ready');
    Http::assertNothingSent();
});

it('answers the onboarding state when reading Lepo fails unexpectedly', function (): void {
    $user = pilotUser();
    useLepoPageWithArrayCache();
    endpointCardholder($user, 'in_review');
    Http::fake(fn () => throw new RuntimeException('unexpected'));

    $this->getJson('/api/v1/cards/onboarding')->assertOk()->assertJsonPath('data.step', 'kyc_review');
});

it('describes the card product in our own words, provider-neutral', function (): void {
    pilotUser();
    Http::fake();
    config([
        'cardissuance.providers.lepo_topup_min'              => '5.00',
        'cardissuance.providers.lepo_topup_max'              => '1000.00',
        'cardissuance.providers.lepo_withdrawals_enabled'    => true,
        'cardissuance.providers.lepo_withdrawal_networks'    => 'arbitrum,polygon',
        'cardissuance.providers.lepo_withdrawal_chain_codes' => 'polygon:MATIC,arbitrum:ARB',
    ]);

    $product = $this->getJson('/api/v1/cards/onboarding')->assertOk()->json('data.card_product');

    expect($product)->toBe([
        'id'              => 'zelta-virtual-visa',
        'name'            => 'Zelta Visa card',
        'network'         => 'visa',
        'form'            => 'virtual',
        'currency'        => 'USD',
        'phone_wallets'   => ['google_pay'],
        'works_online'    => true,
        'atm'             => false,
        'issued_in'       => null,
        'topup_assets'    => ['USDC'],
        'topup_limits'    => ['asset' => 'USDC', 'min' => '5.00', 'max' => '1000.00'],
        'withdrawal_fees' => [
            ['network' => 'arbitrum', 'asset' => 'USDC', 'amount' => '0.22'],
            ['network' => 'polygon', 'asset' => 'USDC', 'amount' => '0.20'],
        ],
    ])->and(json_encode($product))->not->toContain('lepo');
});

it('lists no withdrawal fees while withdrawals are off, and no product when cards are not offered', function (): void {
    pilotUser();
    Http::fake();
    config(['cardissuance.providers.lepo_withdrawals_enabled' => false]);

    $this->getJson('/api/v1/cards/onboarding')->assertOk()->assertJsonPath('data.card_product.withdrawal_fees', []);

    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);
    $this->getJson('/api/v1/cards/onboarding')->assertOk()->assertJsonPath('data.card_product', null);
});
