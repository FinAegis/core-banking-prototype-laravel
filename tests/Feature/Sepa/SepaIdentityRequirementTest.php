<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\KycVerification;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Models\SepaAccountIban;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaResidenceDeclaration;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LedgerBalances;

/*
 * SEPA (an IBAN, a payment, a payee name check) needs a completed identity
 * check (legal review of 2026-12-18, point M2). The demo is exempt. The test
 * suite turns the requirement off by default (tests/TestCase.php), so both sides of
 * the switch are tested here.
 */

beforeEach(function (): void {
    config([
        'cache.default'                  => 'array',
        'sepa.enabled'                   => true,
        'sepa.transport'                 => 'simulator',
        'sepa.participant_bic'           => 'FINALT21XXX',
        'sepa.bank_code'                 => '12345',
        'sepa.screening.provider'        => 'simulated',
        'sepa.screening.simulated_names' => ['SANCTIONED PERSON'],
        'sepa.identity_check_required'   => true,
        'demo.mode'                      => false,
    ]);
    $this->user = User::factory()->create(['name' => 'Ona Onaitė']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 100000);
    Sanctum::actingAs($this->user, ['read', 'write', 'delete']);
});

function idReqVerify(User $user): void
{
    $user->forceFill(['kyc_status' => 'approved', 'kyc_expires_at' => now()->addYear()])->save();
    KycVerification::create([
        'user_id'            => $user->id,
        'type'               => KycVerification::TYPE_IDENTITY,
        'status'             => KycVerification::STATUS_COMPLETED,
        'provider'           => 'ondato',
        'provider_reference' => 'idv-' . Str::random(10),
        'target_level'       => 'verified',
        'verification_data'  => [],
        'first_name'         => 'Ona',
        'last_name'          => 'Onaitė',
        'completed_at'       => now(),
    ]);
    // SEPA also needs the country where the customer lives (step 5e).
    SepaResidenceDeclaration::query()->firstOrCreate(['user_id' => $user->id], ['residence_country' => 'LT', 'declared_at' => now()]);
}

/** @return array<string, string> */
function idReqPayment(string $accountUuid): array
{
    return [
        'account_uuid'  => $accountUuid,
        'creditor_name' => 'Hans Muster',
        'creditor_iban' => 'DE89370400440532013000',
        'amount'        => '12.50',
    ];
}

it('gives no IBAN, takes no payment and makes no payee check without a completed identity check', function (): void {
    $this->getJson('/api/v1/sepa/account?account_uuid=' . $this->account->uuid)
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'ERR_SEPA_015');
    $this->postJson('/api/v1/sepa/payments', idReqPayment($this->account->uuid), ['Idempotency-Key' => 'id-req-pay-0001'])
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'ERR_SEPA_015');
    $this->postJson('/api/v1/sepa/payee-checks', ['iban' => 'DE89370400440532013000', 'name' => 'Hans Muster'])
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'ERR_SEPA_015');
    $this->actingAs($this->user)->get('/wallet/sepa')->assertStatus(403)->assertSee('Complete the identity check');

    expect(SepaAccountIban::query()->count())->toBe(0)
        ->and(SepaPayment::query()->count())->toBe(0);
});

it('refuses a SEPA payment on every path, payment rails and GraphQL included', function (): void {
    $refused = null;
    try {
        app(SepaPaymentService::class)->send($this->user, new OutgoingPayment($this->account->uuid, 'Hans Muster', 'DE89370400440532013000', null, '12.50', null, 'id-req-svc-0001'));
    } catch (SepaPaymentRefused $e) {
        $refused = $e->errorCode;
    }

    expect($refused)->toBe('ERR_SEPA_015');
    $this->postJson('/api/v1/payment-rails/send', [
        'amount'      => '12.50', 'currency' => 'EUR', 'country' => 'DE', 'account_uuid' => $this->account->uuid,
        'beneficiary' => ['name' => 'Hans Muster', 'iban' => 'DE89370400440532013000'],
    ], ['Idempotency-Key' => 'id-req-rail-0001'])->assertStatus(403);
    $graphql = $this->postJson('/graphql', [
        'query'     => 'mutation($account: ID, $key: String) { paymentRailsSend(amount: "12.50", currency: "EUR", country: "DE", accountUuid: $account, idempotencyKey: $key, beneficiary: {name: "Hans Muster", iban: "DE89370400440532013000"}) { transaction_id } }',
        'variables' => ['account' => $this->account->uuid, 'key' => 'id-req-gql-0001'],
    ]);
    expect((string) json_encode($graphql->json('errors')))->toContain('ERR_SEPA_015')
        ->and(SepaPayment::query()->count())->toBe(0);
});

it('needs an identity check that is still valid and an approved identity status', function (): void {
    idReqVerify($this->user);
    $this->getJson('/api/v1/sepa/account?account_uuid=' . $this->account->uuid)->assertOk();

    $this->user->forceFill(['kyc_expires_at' => now()->subDay()])->save();
    $this->getJson('/api/v1/sepa/account?account_uuid=' . $this->account->uuid)->assertStatus(403);

    $this->user->forceFill(['kyc_status' => 'rejected', 'kyc_expires_at' => null])->save();
    $this->getJson('/api/v1/sepa/account?account_uuid=' . $this->account->uuid)->assertStatus(403);
});

it('opens SEPA once the identity check is completed', function (): void {
    idReqVerify($this->user);

    $this->getJson('/api/v1/sepa/account?account_uuid=' . $this->account->uuid)->assertOk()->assertJsonPath('data.account_uuid', $this->account->uuid);
    $this->postJson('/api/v1/sepa/payee-checks', ['iban' => 'DE89370400440532013000', 'name' => 'Hans Muster'])->assertOk();
    $this->actingAs($this->user)->get('/wallet/sepa')->assertOk();
});

it('lets the demo use SEPA without an identity check', function (): void {
    config(['demo.mode' => true]);

    $this->getJson('/api/v1/sepa/account?account_uuid=' . $this->account->uuid)->assertOk();
    $this->actingAs($this->user)->get('/wallet/sepa')->assertOk();
});

it('lets SEPA through without an identity check when the requirement is switched off', function (): void {
    config(['sepa.identity_check_required' => false]);

    $this->getJson('/api/v1/sepa/account?account_uuid=' . $this->account->uuid)->assertOk();
});

/** @return array{name: string, category: string, result: string, detail: string} */
function idReqEnvCheck(): array
{
    Illuminate\Support\Facades\Artisan::call('ops:verify-env', ['--json' => true]);

    /** @var array{checks: list<array{name: string, category: string, result: string, detail: string}>} $decoded */
    $decoded = json_decode(Illuminate\Support\Facades\Artisan::output(), true);

    return collect($decoded['checks'])->keyBy('name')->get('sepa.identity') ?? ['name' => 'sepa.identity', 'category' => '', 'result' => 'MISSING', 'detail' => ''];
}

it('fails the environment check in production when SEPA is on without the identity requirement', function (): void {
    expect(idReqEnvCheck()['result'])->toBe('PASS');

    config(['sepa.identity_check_required' => false]);
    expect(idReqEnvCheck()['result'])->toBe('WARN');

    app()->detectEnvironment(fn (): string => 'production');
    try {
        expect(idReqEnvCheck()['result'])->toBe('FAIL');
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }

    config(['sepa.enabled' => false]);
    expect(idReqEnvCheck()['result'])->toBe('SKIP');
});

describe('the wallet pages', function (): void {
    it('gives no IBAN on the bank deposit page without an identity check, and says how to get one', function (): void {
        $this->actingAs($this->user)->get('/wallet/deposit/bank')
            ->assertOk()
            ->assertSee('Your own IBAN is given after the identity check.')
            ->assertDontSee(route('wallet.sepa.index'));

        expect(SepaAccountIban::query()->count())->toBe(0);
    });

    it('shows the IBAN on the bank deposit page once the identity check is completed', function (): void {
        idReqVerify($this->user);

        $this->actingAs($this->user)->get('/wallet/deposit/bank')
            ->assertOk()
            ->assertSee(route('wallet.sepa.index'))
            ->assertDontSee('Your own IBAN is given after the identity check.');
    });

    it('explains on a page of its own why the SEPA pages are closed', function (): void {
        $this->actingAs($this->user)->get('/wallet/sepa')
            ->assertStatus(403)
            ->assertSee('SEPA payments need a completed identity check')
            ->assertSee('Complete the identity check in the ' . config('brand.name') . ' app')
            ->assertSee(route('wallet.index'));
    });
});

it('keeps SEPA closed to a business until an operator has checked who owns and runs it', function (): void {
    idReqVerify($this->user);
    $team = App\Models\Team::factory()->create(['user_id' => $this->user->id, 'personal_team' => true, 'is_business_organization' => true]);
    $this->account->forceFill(['team_id' => $team->id])->save();

    $this->getJson('/api/v1/sepa/account?account_uuid=' . $this->account->uuid)
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'ERR_SEPA_016');
    $this->postJson('/api/v1/sepa/payments', idReqPayment($this->account->uuid), ['Idempotency-Key' => 'id-req-pay-0016'])
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'ERR_SEPA_016');
    $this->actingAs($this->user)->get('/wallet/sepa')->assertStatus(403)
        ->assertSee('SEPA payments open after we check your business')
        ->assertSee(route('support.contact'));

    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $business = app(App\Domain\Sepa\Services\SepaBusinessCustomers::class);
    $business->saveDetails($admin, $team, 'UAB Onos Prekyba', '305000111', 'LT');
    $business->addPerson($admin, $team, App\Domain\Sepa\Models\SepaBusinessPerson::BENEFICIAL_OWNER, 'Ona Onaitė', null, '100', 'LT');
    $business->markChecked($admin, $team);

    $this->getJson('/api/v1/sepa/account?account_uuid=' . $this->account->uuid)->assertOk();
});
