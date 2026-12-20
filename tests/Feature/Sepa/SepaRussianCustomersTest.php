<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Compliance\Models\KycVerification;
use App\Domain\Compliance\Services\GdprService;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaBusinessPerson;
use App\Domain\Sepa\Models\SepaResidenceDeclaration;
use App\Domain\Sepa\Services\RussiaMeasures;
use App\Domain\Sepa\Services\SepaBusinessCustomers;
use App\Domain\Sepa\Services\SepaIdentityCheck;
use App\Filament\Admin\Resources\SepaResidenceDeclarationResource\Pages\ListSepaResidenceDeclarations;
use App\Models\Team;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\Support\LedgerBalances;

/*
 * Step 5e of the sanctions work (legal review of 2026-12-18, point S3):
 * Council Regulation (EU) No 833/2014, Article 5b, bans payment services
 * and electronic money for Russian nationals, people who live in Russia and
 * companies established there. Citizens of the European Union, the European
 * Economic Area and Switzerland are exempt, and so are people with a
 * residence permit there. The owner decided on 2026-12-20 that SEPA stays
 * closed to them unless a compliance officer has recorded an exemption.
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
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 100000);
    $this->admin = User::factory()->create(['email' => 'admin@example.test']);
    $this->admin->assignRole('admin');
    $this->officer = User::factory()->create(['email' => 'officer@example.test']);
    $this->officer->assignRole(['admin', 'compliance_officer']);
});

function ruVerify(User $user, ?string $nationality = 'LTU', ?string $documentCountry = 'LTU'): void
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
        'last_name'          => 'Onaite',
        'nationality'        => $nationality,
        'document_country'   => $documentCountry,
        'completed_at'       => now(),
    ]);
}

/**
 * @return TestResponse<SymfonyResponse>
 */
function ruAccount(PHPUnitTestCase $test, User $user, Account $account): TestResponse
{
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    return $test->getJson('/api/v1/sepa/account?account_uuid=' . $account->uuid);
}

/**
 * @return TestResponse<SymfonyResponse>
 */
function ruDeclare(PHPUnitTestCase $test, User $user, string $country): TestResponse
{
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    return $test->postJson('/api/v1/sepa/residence', ['country' => $country]);
}

it('asks for the country where the customer lives before SEPA opens', function (): void {
    ruVerify($this->user);

    ruAccount($this, $this->user, $this->account)->assertStatus(403)
        ->assertJsonPath('error.code', 'ERR_SEPA_017')
        ->assertJsonPath('error.message', 'Tell us the country where you live before you use SEPA payments.');

    ruDeclare($this, $this->user, 'lt')->assertOk()->assertJsonPath('data.residence_country', 'LT');
    ruAccount($this, $this->user, $this->account)->assertOk();
    expect(AuditLog::query()->where('action', 'sepa.residence_declared')->count())->toBe(1);
});

it('refuses a country that is not a two-letter code', function (): void {
    ruVerify($this->user);

    ruDeclare($this, $this->user, 'Lithuania')->assertStatus(422)->assertJsonValidationErrors(['country']);
    expect(SepaResidenceDeclaration::query()->count())->toBe(0);
});

it('keeps the country: the same one again succeeds, another one is refused', function (): void {
    ruVerify($this->user);
    ruDeclare($this, $this->user, 'LT')->assertOk();

    ruDeclare($this, $this->user, 'LT')->assertOk();
    ruDeclare($this, $this->user, 'DE')->assertStatus(422)->assertJsonPath('error.code', 'ERR_SEPA_019');

    expect(SepaResidenceDeclaration::query()->sole()->residence_country)->toBe('LT');
});

it('refuses SEPA to a Russian national without an exemption', function (string $nationality): void {
    ruVerify($this->user, $nationality, 'LTU');
    ruDeclare($this, $this->user, 'LT')->assertOk();

    ruAccount($this, $this->user, $this->account)->assertStatus(403)
        ->assertJsonPath('error.code', 'ERR_SEPA_018')
        ->assertJsonPath('error.message', fn (string $message): bool => str_contains($message, 'citizens and residents of Russia'));
})->with(['RUS', 'RU', 'rus']);

it('refuses SEPA to the holder of a Russian identity document even without a nationality', function (): void {
    ruVerify($this->user, null, 'RUS');
    ruDeclare($this, $this->user, 'LT')->assertOk();

    ruAccount($this, $this->user, $this->account)->assertStatus(403)->assertJsonPath('error.code', 'ERR_SEPA_018');
});

it('refuses SEPA to someone who lives in Russia', function (): void {
    ruVerify($this->user);
    ruDeclare($this, $this->user, 'RU')->assertOk();

    ruAccount($this, $this->user, $this->account)->assertStatus(403)->assertJsonPath('error.code', 'ERR_SEPA_018');
});

it('opens SEPA to a Russian national with an exemption a compliance officer recorded', function (): void {
    ruVerify($this->user, 'RUS', 'RUS');
    ruDeclare($this, $this->user, 'LT')->assertOk();

    app(RussiaMeasures::class)->recordExemption($this->officer, $this->user, RussiaMeasures::RESIDENCE_PERMIT, 'LT', now()->addYear()->toDateString(), 'Permanent residence permit seen.');

    ruAccount($this, $this->user, $this->account)->assertOk();
    expect(AuditLog::query()->where('action', 'sepa.russia_exemption_recorded')->count())->toBe(1);
});

it('closes SEPA again on the day after a residence permit ends', function (): void {
    // Late in the evening by universal time it is already the next day in
    // Vilnius, where the end date is read.
    $this->travelTo(Carbon\CarbonImmutable::parse('2026-12-20 22:30:00', 'UTC'));
    ruVerify($this->user, 'RUS', 'RUS');
    ruDeclare($this, $this->user, 'LT')->assertOk();
    app(RussiaMeasures::class)->recordExemption($this->officer, $this->user, RussiaMeasures::RESIDENCE_PERMIT, 'LT', Carbon\CarbonImmutable::now('Europe/Vilnius')->addDays(2)->toDateString(), 'Temporary residence permit seen.');
    ruAccount($this, $this->user, $this->account)->assertOk();

    $this->travel(2)->days();
    ruAccount($this, $this->user, $this->account)->assertOk();

    $this->travel(1)->days();
    ruAccount($this, $this->user, $this->account)->assertStatus(403)->assertJsonPath('error.code', 'ERR_SEPA_018');
});

it('takes an exemption only from a compliance officer, for a country of the European Union, the European Economic Area or Switzerland', function (): void {
    ruVerify($this->user, 'RUS', 'RUS');
    ruDeclare($this, $this->user, 'LT')->assertOk();
    $measures = app(RussiaMeasures::class);

    expect(fn () => $measures->recordExemption($this->admin, $this->user, RussiaMeasures::CITIZENSHIP, 'LT', null, 'Passport seen.'))
        ->toThrow(SepaOperatorRefused::class, 'Only an administrator with the compliance officer role')
        ->and(fn () => $measures->recordExemption($this->officer, $this->user, RussiaMeasures::CITIZENSHIP, 'US', null, 'Passport seen.'))
        ->toThrow(SepaOperatorRefused::class, 'The exemption needs a country of the European Union, the European Economic Area or Switzerland.')
        ->and(fn () => $measures->recordExemption($this->officer, $this->user, 'visa', 'LT', null, 'Visa seen.'))
        ->toThrow(SepaOperatorRefused::class, 'Choose citizenship or a residence permit.')
        ->and(fn () => $measures->recordExemption($this->officer, $this->user, RussiaMeasures::CITIZENSHIP, 'LT', null, ' '))
        ->toThrow(SepaOperatorRefused::class, 'Write down which document was checked.');
    ruAccount($this, $this->user, $this->account)->assertStatus(403);
});

it('lets a compliance officer remove an exemption and change the country', function (): void {
    ruVerify($this->user);
    ruDeclare($this, $this->user, 'LT')->assertOk();
    $measures = app(RussiaMeasures::class);

    $measures->changeCountry($this->officer, $this->user, 'RU', 'The customer moved to Russia, says the letter of 3 December.');
    ruAccount($this, $this->user, $this->account)->assertStatus(403)->assertJsonPath('error.code', 'ERR_SEPA_018');

    $measures->recordExemption($this->officer, $this->user, RussiaMeasures::CITIZENSHIP, 'LT', null, 'Lithuanian passport seen.');
    ruAccount($this, $this->user, $this->account)->assertOk();

    $measures->removeExemption($this->officer, $this->user, 'The passport was found to be forged.');
    ruAccount($this, $this->user, $this->account)->assertStatus(403);

    expect(fn () => $measures->changeCountry($this->admin, $this->user, 'LT', 'Back home.'))->toThrow(SepaOperatorRefused::class, 'compliance officer')
        ->and(AuditLog::query()->where('action', 'sepa.residence_changed')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'sepa.russia_exemption_removed')->count())->toBe(1);
});

it('closes SEPA for the owner and the members of a business registered in Russia, even with an exemption', function (): void {
    $owner = User::factory()->create(['name' => 'Rasa Steponaviciute']);
    $owner->assignRole('customer_business');
    $team = Team::factory()->create(['user_id' => $owner->id, 'name' => 'Pavyzdys', 'personal_team' => true, 'is_business_organization' => true]);
    $owner->forceFill(['current_team_id' => $team->id])->save();
    $account = Account::factory()->create(['user_uuid' => $owner->uuid, 'team_id' => $team->id]);
    ruVerify($owner);
    ruDeclare($this, $owner, 'LT')->assertOk();
    $business = app(SepaBusinessCustomers::class);
    $business->saveDetails($this->admin, $team, 'OOO Primer', '1027700000000', 'RU');
    $business->addPerson($this->admin, $team, SepaBusinessPerson::BENEFICIAL_OWNER, 'Rasa Steponaviciute', '1980-02-03', '100', 'LT');
    $business->markChecked($this->admin, $team);
    app(RussiaMeasures::class)->recordExemption($this->officer, $owner, RussiaMeasures::CITIZENSHIP, 'LT', null, 'Lithuanian passport seen.');

    ruAccount($this, $owner, $account)->assertStatus(403)->assertJsonPath('error.code', 'ERR_SEPA_018');

    $member = User::factory()->create(['name' => 'Jonas Jonaitis']);
    $team->users()->attach($member, ['role' => 'editor']);
    $memberAccount = Account::factory()->create(['user_uuid' => $member->uuid, 'team_id' => $team->id]);
    ruVerify($member);
    ruDeclare($this, $member, 'LT')->assertOk();
    ruAccount($this, $member, $memberAccount)->assertStatus(403)->assertJsonPath('error.code', 'ERR_SEPA_018');
});

it('leaves the rule out where no identity check is required', function (): void {
    config(['sepa.identity_check_required' => false]);

    ruAccount($this, $this->user, $this->account)->assertOk();
    expect(app(SepaIdentityCheck::class)->refusal($this->user))->toBeNull();
});

it('asks for the country on the web page and stores it', function (): void {
    ruVerify($this->user);
    $this->actingAs($this->user);

    $this->get('/wallet/sepa')->assertStatus(403)->assertSee('Tell us the country where you live');
    $this->post('/wallet/sepa/residence', ['country' => 'Lithuania'])->assertSessionHasErrors('country');
    $this->post('/wallet/sepa/residence', ['country' => 'LT'])->assertRedirect('/wallet/sepa');

    expect(SepaResidenceDeclaration::query()->sole()->residence_country)->toBe('LT');
    $this->get('/wallet/sepa')->assertOk();
});

it('tells a Russian national on the web page why SEPA is closed', function (): void {
    ruVerify($this->user, 'RUS', 'RUS');
    ruDeclare($this, $this->user, 'LT')->assertOk();
    $this->actingAs($this->user);

    $this->get('/wallet/sepa')->assertStatus(403)
        ->assertSee('European Union rules do not allow them for citizens and residents of Russia')
        ->assertSee('Contact support');
});

it('exports the declaration to the customer', function (): void {
    ruVerify($this->user);
    ruDeclare($this, $this->user, 'LT')->assertOk();

    $export = app(GdprService::class)->exportUserData($this->user);

    expect($export['sepa_residence']['residence_country'] ?? null)->toBe('LT')
        ->and($export['sepa_residence'])->toHaveKey('declared_at');
});

it('lets a compliance officer record an exemption on the admin page', function (): void {
    ruVerify($this->user, 'RUS', 'RUS');
    ruDeclare($this, $this->user, 'LT')->assertOk();
    $declaration = SepaResidenceDeclaration::query()->sole();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus(true);
    $this->actingAs($this->officer);

    Livewire::test(ListSepaResidenceDeclarations::class)
        ->assertCanSeeTableRecords([$declaration])
        ->callTableAction('exemption', $declaration, data: ['kind' => 'residence_permit', 'country' => 'LT', 'until' => now()->addYear()->toDateString(), 'note' => 'Permanent residence permit seen.'])
        ->assertHasNoTableActionErrors();

    expect($declaration->refresh()->exemption)->toBe('residence_permit');
    ruAccount($this, $this->user, $this->account)->assertOk();
});

it('answers the same country when two statements arrive at once', function (): void {
    $raced = false;
    SepaResidenceDeclaration::creating(function (SepaResidenceDeclaration $declaration) use (&$raced): void {
        if ($raced) {
            return;
        }
        $raced = true;
        Illuminate\Support\Facades\DB::table('sepa_residence_declarations')->insert([
            'user_id'           => $declaration->user_id,
            'residence_country' => 'LT',
            'declared_at'       => now(),
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);
    });

    ruDeclare($this, $this->user, 'LT')->assertOk()->assertJsonPath('data.residence_country', 'LT');
    expect(SepaResidenceDeclaration::query()->where('user_id', $this->user->id)->count())->toBe(1);
});

it('asks for the country on the bank deposit page instead of the identity check', function (): void {
    ruVerify($this->user);

    $this->actingAs($this->user)->get('/wallet/deposit/bank')
        ->assertOk()
        ->assertSee('Your own IBAN is given once you tell us the country where you live.')
        ->assertSee(route('wallet.sepa.index'))
        ->assertDontSee('Complete the identity check');
});

it('tells a Russian national on the bank deposit page that SEPA is not available', function (): void {
    ruVerify($this->user, 'RUS');
    ruDeclare($this, $this->user, 'LT')->assertOk();

    $this->actingAs($this->user)->get('/wallet/deposit/bank')
        ->assertOk()
        ->assertSee('SEPA payments are not available on this account.')
        ->assertDontSee('Complete the identity check');
});

it('keeps a business closed until its country of registration is entered', function (): void {
    $owner = User::factory()->create(['name' => 'Rasa Steponaviciute']);
    $owner->assignRole('customer_business');
    $team = Team::factory()->create(['user_id' => $owner->id, 'name' => 'Pavyzdys', 'personal_team' => true, 'is_business_organization' => true]);
    $business = app(SepaBusinessCustomers::class);
    $business->saveDetails($this->admin, $team, 'UAB Pavyzdys', '305123456', null);
    $business->addPerson($this->admin, $team, SepaBusinessPerson::BENEFICIAL_OWNER, 'Rasa Steponaviciute', '1980-02-03', '100', 'LT');

    expect(fn () => $business->markChecked($this->admin, $team))->toThrow(SepaOperatorRefused::class, 'Enter the country where the company is registered first.');

    // A business checked before the country became required stays closed.
    SepaBusinessCustomers::profile($team)?->forceFill(['checked_at' => now(), 'checked_by' => $this->admin->id])->save();
    expect(SepaBusinessCustomers::ready($team))->toBeFalse();

    $business->saveDetails($this->admin, $team, 'UAB Pavyzdys', '305123456', 'LT');
    $business->markChecked($this->admin, $team);
    expect(SepaBusinessCustomers::ready($team))->toBeTrue();
});
