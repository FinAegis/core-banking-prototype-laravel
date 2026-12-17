<?php

declare(strict_types=1);

use App\Domain\CardIssuance\Models\CardFundingAccount;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Providers\CardholderProfile;
use App\Domain\CardIssuance\Providers\CardProviderException;
use App\Domain\CardIssuance\Providers\Lepo\LepoCardOnboarding;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'cardissuance.issuers.lepo.base_url'           => 'https://lepo.test/api/v2',
        'cardissuance.issuers.lepo.api_key'            => 'test-key',
        'cardissuance.providers.lepo_deposit_networks' => 'arbitrum,polygon',
    ]);
});

function lepoProfile(string $nationality = 'LT', string $country = 'LT'): CardholderProfile
{
    return new CardholderProfile(
        firstName: 'Ada',
        lastName: 'Lovelace',
        email: 'ada@example.com',
        phone: '+37060000000',
        country: $country,
        nationality: $nationality,
        occupation: 'engineer',
        annualSalary: '30001-50000',
        accountPurpose: 'spending',
        expectedMonthlyVolume: '1001-5000',
        documentIssueDate: '2020-05-01',
    );
}

function lepoCardholderFor(User $user, string $status = 'pending'): Cardholder
{
    $cardholder = new Cardholder();
    $cardholder->forceFill([
        'user_id'           => $user->id, 'provider' => 'lepo', 'first_name' => 'Ada', 'last_name' => 'Lovelace',
        'kyc_status'        => $status, 'issuer_cardholder_id' => '12345',
        'verification_data' => ['questionnaire' => lepoProfile()->questionnaire()],
    ]);
    $cardholder->save();

    return $cardholder;
}

it('creates a lepo user and a local cardholder', function (): void {
    Http::fake(['lepo.test/api/v2/users' => Http::response(['id' => 12345, 'externalUserId' => 'x', 'kycStatus' => 'NOT_STARTED'], 201)]);
    $user = User::factory()->create();

    $cardholder = app(LepoCardOnboarding::class)->createCardholder($user, lepoProfile());

    expect($cardholder->provider)->toBe('lepo')
        ->and($cardholder->issuer_cardholder_id)->toBe('12345')
        ->and($cardholder->kyc_status)->toBe('pending')
        ->and($cardholder->verification_data['questionnaire']['occupation'] ?? null)->toBe('engineer');
    // Lepo needs only the email, the names and our user id; the issuer takes
    // the other details from the identity check (Lepo, 2026-12-16). The phone
    // is still sent: every Lepo user so far had one on the user record, and a
    // card open that reads it there and is refused still costs the issue fee.
    Http::assertSent(fn (Request $request): bool => $request['externalUserId'] === $user->uuid
        && array_keys($request->data()) === ['email', 'firstName', 'lastName', 'externalUserId', 'phone', 'country']
        && $request['phone'] === '+37060000000'
        && $request['country'] === 'LT');
    expect($cardholder->phone)->toBe('+37060000000')->and($cardholder->shipping_address_line1)->toBeNull()
        ->and($cardholder->verification_data)->not->toHaveKey('date_of_birth');
});

it('refuses US nationals before calling lepo', function (string $nationality, string $country): void {
    Http::fake();

    expect(fn () => app(LepoCardOnboarding::class)->createCardholder(User::factory()->create(), lepoProfile($nationality, $country)))
        ->toThrow(CardProviderException::class);
    Http::assertNothingSent();
})->with([['US', 'LT'], ['LT', 'US']]);

it('adopts the existing Lepo user on a 409', function (): void {
    $user = User::factory()->create();
    Http::fake([
        'lepo.test/api/v2/users?*' => Http::response(['users' => [['id' => 777, 'externalUserId' => $user->uuid]], 'total' => 1]),
        'lepo.test/api/v2/users'   => Http::response(['message' => 'exists', 'code' => 'USER_EXISTS'], 409),
    ]);

    $cardholder = app(LepoCardOnboarding::class)->createCardholder($user, lepoProfile());

    expect($cardholder->issuer_cardholder_id)->toBe('777');
});

it('hands out a signed identity-check page by default', function (): void {
    Http::fake();
    $cardholder = lepoCardholderFor(User::factory()->create());

    $start = app(LepoCardOnboarding::class)->startKyc($cardholder)->toArray();

    expect($start['method'])->toBe('hosted_url')
        ->and($start['url'] ?? '')->toContain('/cards/kyc/' . $cardholder->id . '?')
        ->and($start['url'] ?? '')->toContain('signature=')
        ->and($start['expires_at'] ?? null)->not->toBeNull()
        ->and($cardholder->fresh()?->kyc_status)->toBe('pending');
    // The page asks Lepo for the token when it opens, not when the link is made.
    Http::assertNothingSent();
});

it('builds the identity-check link from APP_URL over https in production', function (): void {
    Http::fake();
    config(['app.url' => 'http://zelta.app']);
    app()->detectEnvironment(fn (): string => 'production');
    $cardholder = lepoCardholderFor(User::factory()->create());

    $url = (string) app(LepoCardOnboarding::class)->startKyc($cardholder)->url;

    app()->detectEnvironment(fn (): string => 'testing');
    expect($url)->toStartWith('https://zelta.app/cards/kyc/' . $cardholder->id . '?');
});

it('forgets that the check was sent once Lepo changes the status', function (): void {
    Http::fake(['lepo.test/api/v2/users/12345/kyc/detailed-status' => Http::response(['cardIssuerKycApproved' => false, 'interlace' => ['status' => 'action_required', 'requiredAction' => 'RESUBMIT']])]);
    $cardholder = lepoCardholderFor(User::factory()->create());
    $cardholder->forceFill(['verification_data' => [...($cardholder->verification_data ?? []), 'kyc_submitted_at' => now()->toIso8601String()]])->save();

    app(LepoCardOnboarding::class)->refreshKycStatus($cardholder);

    expect($cardholder->fresh()?->kyc_status)->toBe('action_required')
        ->and($cardholder->fresh()?->verification_data)->not->toHaveKey('kyc_submitted_at')
        ->and($cardholder->fresh()?->verification_data['questionnaire'] ?? null)->not->toBeNull();
});

it('gets a web identity-check token with the questionnaire answers', function (): void {
    Http::fake(['lepo.test/api/v2/users/12345/kyc/sumsub-access-token' => Http::response(['success' => true, 'token' => 'web-token', 'userId' => '12345'])]);
    $cardholder = lepoCardholderFor(User::factory()->create());

    expect(app(LepoCardOnboarding::class)->webKycToken($cardholder))->toBe('web-token');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/users/12345/kyc/sumsub-access-token')
        && $request['occupation'] === 'engineer' && $request['documentIssueDate'] === '2020-05-01');
});

it('refuses a web identity-check answer without a token', function (): void {
    Http::fake(['lepo.test/api/v2/users/12345/kyc/sumsub-access-token' => Http::response(['success' => true, 'token' => null])]);
    $cardholder = lepoCardholderFor(User::factory()->create());

    expect(fn () => app(LepoCardOnboarding::class)->webKycToken($cardholder))->toThrow(CardProviderException::class);
});

it('starts a SumSub SDK session', function (): void {
    config(['cardissuance.providers.lepo_kyc_method' => 'sumsub_sdk']);
    Http::fake(['lepo.test/api/v2/users/12345/kyc/sumsub-access-token' => Http::response(['success' => true, 'token' => 'sdk-token', 'userId' => '12345'])]);
    $cardholder = lepoCardholderFor(User::factory()->create());

    $start = app(LepoCardOnboarding::class)->startKyc($cardholder);

    expect($start->toArray())->toBe(['method' => 'sumsub_sdk', 'token' => 'sdk-token'])
        ->and($cardholder->fresh()?->kyc_status)->toBe('pending');
    Http::assertSent(fn (Request $request): bool => $request['occupation'] === 'engineer' && $request['documentIssueDate'] === '2020-05-01');
});

it('maps the detailed kyc status', function (array $detail, string $expected): void {
    Http::fake(['lepo.test/api/v2/users/12345/kyc/detailed-status' => Http::response($detail)]);
    $cardholder = lepoCardholderFor(User::factory()->create(), 'in_review');

    $refreshed = app(LepoCardOnboarding::class)->refreshKycStatus($cardholder);

    expect($refreshed->kyc_status)->toBe($expected);
    if ($expected === 'verified') {
        expect($refreshed->verified_at)->not->toBeNull();
    }
})->with([
    'approved by the card issuer' => [['lepoFinanceKycApproved' => true, 'cardIssuerKycApproved' => true, 'interlace' => ['status' => 'approved', 'approved' => true]], 'verified'],
    'rejected'                    => [['cardIssuerKycApproved' => false, 'interlace' => ['status' => 'rejected', 'approved' => false, 'reason' => 'x']], 'rejected'],
    'resubmission required'       => [['cardIssuerKycApproved' => false, 'interlace' => ['status' => 'action_required', 'requiredAction' => 'RESUBMIT']], 'action_required'],
    'sumsub only'                 => [['lepoFinanceKycApproved' => true, 'cardIssuerKycApproved' => false, 'interlace' => ['status' => 'pending']], 'in_review'],
    // The card issuer can reject one attempt and ask for new documents; the user may try again.
    'rejected, new documents asked, attempts left' => [['cardIssuerKycApproved' => false, 'interlace' => ['status' => 'rejected', 'approved' => false, 'requiredAction' => 'RESUBMIT_DOCUMENTS', 'attempts' => 1, 'maxAttempts' => 3]], 'action_required'],
    'rejected, document sets to send again'        => [['cardIssuerKycApproved' => false, 'interlace' => ['status' => 'rejected', 'resubmissionDocSets' => ['IDENTITY'], 'attempts' => 2, 'maxAttempts' => 3]], 'action_required'],
    'rejected, new documents asked, no counts'     => [['cardIssuerKycApproved' => false, 'interlace' => ['status' => 'rejected', 'requiredAction' => 'RESUBMIT_DOCUMENTS']], 'action_required'],
    'rejected, no attempts left'                   => [['cardIssuerKycApproved' => false, 'interlace' => ['status' => 'rejected', 'requiredAction' => 'RESUBMIT_DOCUMENTS', 'attempts' => 3, 'maxAttempts' => 3]], 'rejected'],
    'approval wins over a stale required action'   => [['cardIssuerKycApproved' => true, 'interlace' => ['status' => 'approved', 'approved' => true, 'requiredAction' => 'RESUBMIT_DOCUMENTS']], 'verified'],
]);

it('keeps the reason Lepo gives when the user has to send documents again', function (): void {
    Http::fake(['lepo.test/api/v2/users/12345/kyc/detailed-status' => Http::response(['cardIssuerKycApproved' => false, 'interlace' => [
        'status' => 'rejected', 'requiredAction' => 'RESUBMIT_DOCUMENTS', 'attempts' => 1, 'maxAttempts' => 3, 'reason' => 'The photo is blurred.',
    ]])]);
    $cardholder = lepoCardholderFor(User::factory()->create(), 'in_review');

    $refreshed = app(LepoCardOnboarding::class)->refreshKycStatus($cardholder);

    expect($refreshed->kyc_status)->toBe('action_required')
        ->and($refreshed->kyc_rejection_reason)->toBe('The photo is blurred.')
        ->and($refreshed->verification_data['lepo_kyc_status']['interlace']['maxAttempts'] ?? null)->toBe(3);
});

it('opens the funding account once', function (): void {
    Http::fake(['lepo.test/api/v2/users/create-interlace-account/12345' => Http::response(['success' => true, 'interlaceAccountId' => 'ia-1'])]);
    $cardholder = lepoCardholderFor(User::factory()->create(), 'verified');
    $onboarding = app(LepoCardOnboarding::class);

    $first = $onboarding->openFundingAccount($cardholder);
    $second = $onboarding->openFundingAccount($cardholder);

    expect($first->id)->toBe($second->id)
        ->and($first->status)->toBe('active')
        ->and($first->provider_account_id)->toBe('ia-1')
        ->and(CardFundingAccount::query()->count())->toBe(1);
    Http::assertSentCount(1);
});

it('treats an already open funding account as open', function (): void {
    Http::fake(['lepo.test/*' => Http::response(['message' => 'exists', 'code' => 'ACCOUNT_EXISTS'], 409)]);

    $account = app(LepoCardOnboarding::class)->openFundingAccount(lepoCardholderFor(User::factory()->create(), 'verified'));

    expect($account->status)->toBe('active');
});

it('stores only the offered USDC networks', function (): void {
    Http::fake(['lepo.test/api/v2/users/12345/crypto-addresses' => Http::response(['userId' => 12345, 'addresses' => [
        ['address' => '0xarb', 'currency' => 'USDC', 'network' => 'ARBITRUM', 'isActive' => true],
        ['address' => '0xpol', 'currency' => 'USDC', 'chain' => '137', 'isActive' => true],
        ['address' => '0xusdt', 'currency' => 'USDT', 'network' => 'ARBITRUM', 'isActive' => true],
        ['address' => 'Ttron', 'currency' => 'USDC', 'network' => 'TRON', 'isActive' => true],
        ['address' => '0xold', 'currency' => 'USDC.e', 'network' => 'POLYGON', 'isActive' => true],
        ['address' => '0xoff', 'currency' => 'USDC', 'network' => 'BASE', 'isActive' => true],
    ]])]);
    $cardholder = lepoCardholderFor(User::factory()->create(), 'verified');
    $account = CardFundingAccount::create(['user_id' => $cardholder->user_id, 'cardholder_id' => $cardholder->id, 'provider' => 'lepo', 'status' => 'active']);

    $stored = app(LepoCardOnboarding::class)->syncDepositAddresses($account);

    expect($stored)->toBe(2)
        ->and($account->depositAddresses()->orderBy('network')->pluck('address', 'network')->all())->toBe(['arbitrum' => '0xarb', 'polygon' => '0xpol']);
});

it('accepts an already existing funding account answer', function (): void {
    Http::fake(['lepo.test/*' => Http::response(['success' => false, 'accountAlreadyExists' => true, 'interlaceAccountId' => 'ia-9', 'errorCode' => 'ACCOUNT_EXISTS'])]);

    $account = app(LepoCardOnboarding::class)->openFundingAccount(lepoCardholderFor(User::factory()->create(), 'verified'));

    expect($account->status)->toBe('active')
        ->and($account->provider_account_id)->toBe('ia-9');
});

it('keeps one cardholder when two creates race', function (): void {
    $user = User::factory()->create();
    $existing = lepoCardholderFor($user);
    Http::fake([
        'lepo.test/api/v2/users?*' => Http::response(['users' => [['id' => 12345, 'externalUserId' => $user->uuid]]]),
        'lepo.test/api/v2/users'   => Http::response(['message' => 'exists', 'code' => 'USER_EXISTS'], 409),
    ]);

    $cardholder = app(LepoCardOnboarding::class)->createCardholder($user, lepoProfile());

    expect($cardholder->id)->toBe($existing->id)
        ->and(Cardholder::query()->where('user_id', $user->id)->where('provider', 'lepo')->count())->toBe(1);
});

it('registers the account e-mail at Lepo', function (): void {
    Http::fake(['lepo.test/api/v2/users' => Http::response(['id' => 12345], 201)]);
    $user = User::factory()->create(['email' => 'owner@example.com']);

    app(LepoCardOnboarding::class)->createCardholder($user, lepoProfile());

    Http::assertSent(fn (Request $request): bool => $request['email'] === 'owner@example.com');
});

it('reads the network from either address field', function (): void {
    Http::fake(['lepo.test/api/v2/users/12345/crypto-addresses' => Http::response(['userId' => 12345, 'addresses' => [
        ['address' => '0xarb', 'currency' => 'USDC', 'network' => 'Arbitrum One', 'chain' => 'ARB', 'isActive' => true],
    ]])]);
    $cardholder = lepoCardholderFor(User::factory()->create(), 'verified');
    $account = CardFundingAccount::create(['user_id' => $cardholder->user_id, 'cardholder_id' => $cardholder->id, 'provider' => 'lepo', 'status' => 'active']);

    expect(app(LepoCardOnboarding::class)->syncDepositAddresses($account))->toBe(1);
});

it('deactivates addresses that are no longer offered', function (): void {
    Http::fake(['lepo.test/api/v2/users/12345/crypto-addresses' => Http::response(['userId' => 12345, 'addresses' => [
        ['address' => '0xarb', 'currency' => 'USDC', 'network' => 'ARBITRUM', 'isActive' => true],
    ]])]);
    $cardholder = lepoCardholderFor(User::factory()->create(), 'verified');
    $account = CardFundingAccount::create(['user_id' => $cardholder->user_id, 'cardholder_id' => $cardholder->id, 'provider' => 'lepo', 'status' => 'active']);
    $account->depositAddresses()->create(['provider' => 'lepo', 'network' => 'polygon', 'asset' => 'USDC', 'address' => '0xpol', 'is_active' => true]);

    app(LepoCardOnboarding::class)->syncDepositAddresses($account);

    expect($account->depositAddresses()->where('is_active', true)->pluck('network')->all())->toBe(['arbitrum']);
});

it('reports a decision taken at the identity-check stage', function (string $userStatus, string $expected): void {
    Http::fake([
        'lepo.test/api/v2/users/12345/kyc/detailed-status' => Http::response(['lepoFinanceKycApproved' => false, 'cardIssuerKycApproved' => false, 'interlace' => ['status' => 'not_started']]),
        'lepo.test/api/v2/users/12345'                     => Http::response(['id' => 12345, 'kycStatus' => $userStatus]),
    ]);

    $refreshed = app(LepoCardOnboarding::class)->refreshKycStatus(lepoCardholderFor(User::factory()->create(), 'in_review'));

    expect($refreshed->kyc_status)->toBe($expected);
})->with([['REJECTED', 'rejected'], ['RETRY', 'action_required']]);

it('hands out Lepo\'s own hosted identity-check link when the page switch says lepo', function (): void {
    config(['cardissuance.providers.lepo_kyc_page' => 'lepo']);
    Http::fake(['lepo.test/api/v2/users/12345/sumsub/kyc-url' => Http::response([
        'success' => true, 'accessToken' => 'https://in.sumsub.com/websdk/p/sbx_abc123', 'applicantId' => 'a1', 'status' => 'init',
    ])]);
    $cardholder = lepoCardholderFor(User::factory()->create());

    $start = app(LepoCardOnboarding::class)->startKyc($cardholder)->toArray();

    expect($start['method'])->toBe('hosted_url')
        ->and($start['url'])->toBe('https://in.sumsub.com/websdk/p/sbx_abc123')
        ->and($start)->toHaveKey('expires_at')
        ->and(LepoCardOnboarding::kycMethod())->toBe('hosted_url')
        ->and($cardholder->fresh()?->verification_data['kyc_started_at'] ?? null)->toBeString();
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/users/12345/sumsub/kyc-url')
        && $request['occupation'] === 'engineer' && $request['documentIssueDate'] === '2020-05-01');
});

it('refuses a Lepo hosted link that is not an https address', function (): void {
    config(['cardissuance.providers.lepo_kyc_page' => 'lepo']);
    Http::fake(['lepo.test/api/v2/users/12345/sumsub/kyc-url' => Http::response(['success' => true, 'accessToken' => 'not-a-link'])]);
    $cardholder = lepoCardholderFor(User::factory()->create());

    expect(fn () => app(LepoCardOnboarding::class)->startKyc($cardholder))->toThrow(CardProviderException::class);
});

it('syncs the status when Lepo says the check behind the hosted link is already approved', function (): void {
    config(['cardissuance.providers.lepo_kyc_page' => 'lepo']);
    Http::fake([
        'lepo.test/api/v2/users/12345/sumsub/kyc-url'      => Http::response(['success' => false, 'errorCode' => 'KYC_ALREADY_APPROVED'], 400),
        'lepo.test/api/v2/users/12345/kyc/detailed-status' => Http::response(['lepoFinanceKycApproved' => true, 'cardIssuerKycApproved' => true, 'interlace' => ['status' => 'approved', 'approved' => true]]),
    ]);
    $cardholder = lepoCardholderFor(User::factory()->create());

    expect(fn () => app(LepoCardOnboarding::class)->startKyc($cardholder))->toThrow(CardProviderException::class);
    expect($cardholder->fresh()?->kyc_status)->toBe('verified');
});

it('keeps our own identity-check page unless the switch says lepo', function (): void {
    Http::fake();
    $cardholder = lepoCardholderFor(User::factory()->create());

    $start = app(LepoCardOnboarding::class)->startKyc($cardholder)->toArray();

    expect((string) $start['url'])->toContain('/cards/kyc/');
    Http::assertNothingSent();
});

it('keeps the last status read from Lepo without personal data', function (): void {
    $this->freezeTime();
    Http::fake(['lepo.test/api/v2/users/12345/kyc/detailed-status' => Http::response([
        'lepoFinanceKycApproved' => true, 'bankKycApproved' => true, 'cardIssuerKycApproved' => true,
        'firstName'              => 'Ada', 'email' => 'ada@example.com',
        'interlace'              => ['status' => 'approved', 'approved' => true, 'attempts' => 1, 'requiredAction' => null, 'updatedAt' => '2026-12-01T12:20:50Z', 'documentNumber' => 'AB123'],
        'sumsub'                 => ['reviewAnswer' => 'GREEN', 'applicantId' => 'app-1', 'dateOfBirth' => '1990-01-01'],
    ])]);
    $cardholder = lepoCardholderFor(User::factory()->create(), 'in_review');

    app(LepoCardOnboarding::class)->refreshKycStatus($cardholder);

    $snapshot = $cardholder->fresh()?->verification_data['lepo_kyc_status'] ?? null;
    expect($snapshot)->toBe([
        'checked_at'             => now()->toIso8601String(),
        'lepoFinanceKycApproved' => true,
        'bankKycApproved'        => true,
        'cardIssuerKycApproved'  => true,
        'interlace'              => ['status' => 'approved', 'approved' => true, 'attempts' => 1, 'requiredAction' => null, 'updatedAt' => '2026-12-01T12:20:50Z'],
        'sumsub'                 => ['reviewAnswer' => 'GREEN'],
    ]);
});
