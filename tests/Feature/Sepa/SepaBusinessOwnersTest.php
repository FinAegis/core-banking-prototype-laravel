<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Asset\Models\Asset;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaAccessRequest;
use App\Domain\Sepa\Models\SepaBusinessPerson;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaSanctionsDesignation;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Domain\Sepa\Screening\ManualDesignations;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SanctionsReportPack;
use App\Domain\Sepa\Services\SanctionsReports;
use App\Domain\Sepa\Services\SepaAccessRequests;
use App\Domain\Sepa\Services\SepaBusinessCustomers;
use App\Domain\Sepa\Services\SepaIdentityCheck;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Filament\Admin\Resources\SepaBusinessCustomerResource\Pages\ListSepaBusinessCustomers;
use App\Models\Team;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Support\LedgerBalances;

/*
 * A business customer is screened with its company name and with its
 * beneficial owners, managers and representatives. A hit on any of them is a
 * hit on the customer (legal review of 2026-12-18, point M5). Nobody here is
 * on a real list.
 */

beforeEach(function (): void {
    config([
        'cache.default'                  => 'array',
        'sepa.enabled'                   => true,
        'sepa.transport'                 => 'simulator',
        'sepa.participant_bic'           => 'FINALT21XXX',
        'sepa.bank_code'                 => '12345',
        'sepa.screening.provider'        => 'simulated',
        'sepa.screening.simulated_names' => ['LISTED OWNER', 'LISTED TRADING'],
    ]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
});

/**
 * A business organisation owned by a new user, with an account that has a
 * SEPA IBAN.
 *
 * @return array{0: User, 1: Team}
 */
function sepaBusiness(string $owner = 'Rasa Steponaviciute'): array
{
    $user = User::factory()->create(['name' => $owner]);
    $user->assignRole('customer_business');
    $team = Team::factory()->create(['user_id' => $user->id, 'name' => 'Pavyzdys', 'personal_team' => true, 'is_business_organization' => true]);
    $user->forceFill(['current_team_id' => $team->id])->save();
    $account = Account::factory()->create(['user_uuid' => $user->uuid, 'team_id' => $team->id]);
    app(IbanAllocator::class)->forAccount($account);

    return [$user, $team];
}

/**
 * @param list<array{0: string, 1: string, 2: ?string}> $people role, name, birth date
 */
function sepaBusinessDetails(User $admin, Team $team, string $legalName, array $people): void
{
    $business = app(SepaBusinessCustomers::class);
    $business->saveDetails($admin, $team, $legalName, '305123456', 'LT');
    foreach ($people as [$role, $name, $birthDate]) {
        $business->addPerson($admin, $team, $role, $name, $birthDate, $role === SepaBusinessPerson::BENEFICIAL_OWNER ? '60' : null, 'LT');
    }
    $business->markChecked($admin, $team);
}

it('screens the company and its people, and a hit on an owner is a hit on the customer', function (): void {
    [$owner, $team] = sepaBusiness();
    sepaBusinessDetails($this->admin, $team, 'UAB Pavyzdys', [
        [SepaBusinessPerson::MANAGER, 'Rasa Steponaviciute', '1980-02-03'],
        [SepaBusinessPerson::BENEFICIAL_OWNER, 'Listed Owner', '1961-05-06'],
    ]);

    expect(app(CustomerScreening::class)->status($owner))->toBe(CustomerScreening::BLOCKED);

    $row = SepaCustomerScreening::query()->where('user_id', $owner->id)->sole();
    $case = SepaException::query()->where('type', CustomerScreening::CASE_TYPE)->sole();
    expect($row->subject_source)->toBe('business_person')
        ->and($case->details['name'])->toBe('Listed Owner')
        ->and($case->details['business'])->toBe('UAB Pavyzdys')
        ->and($case->details['business_role'])->toBe('beneficial owner')
        ->and($case->details['birth_date'])->toBe('1961-05-06');
});

it('screens the company name itself', function (): void {
    [$owner, $team] = sepaBusiness();
    sepaBusinessDetails($this->admin, $team, 'UAB Listed Trading', [[SepaBusinessPerson::MANAGER, 'Rasa Steponaviciute', '1980-02-03']]);

    expect(app(CustomerScreening::class)->status($owner))->toBe(CustomerScreening::BLOCKED)
        ->and(SepaCustomerScreening::query()->where('user_id', $owner->id)->value('subject_source'))->toBe('business');
});

it('screens the customer again at once when a person is added or removed', function (): void {
    [$owner, $team] = sepaBusiness();
    sepaBusinessDetails($this->admin, $team, 'UAB Pavyzdys', [[SepaBusinessPerson::MANAGER, 'Rasa Steponaviciute', '1980-02-03']]);
    $screening = app(CustomerScreening::class);
    expect($screening->status($owner))->toBe(CustomerScreening::CLEAR);

    $person = app(SepaBusinessCustomers::class)->addPerson($this->admin, $team, SepaBusinessPerson::REPRESENTATIVE, 'Listed Owner', null, null, null);

    expect(SepaCustomerScreening::query()->where('user_id', $owner->id)->value('status'))->toBe('hit');

    app(SepaBusinessCustomers::class)->removePerson($this->admin, $person);

    expect(SepaBusinessPerson::query()->where('uuid', $person->uuid)->value('removed_at'))->not->toBeNull()
        ->and(SepaBusinessPerson::query()->count())->toBe(2);
});

it('gives a member of the business the status of its owner', function (): void {
    [$owner, $team] = sepaBusiness();
    sepaBusinessDetails($this->admin, $team, 'UAB Pavyzdys', [
        [SepaBusinessPerson::MANAGER, 'Rasa Steponaviciute', '1980-02-03'],
        [SepaBusinessPerson::BENEFICIAL_OWNER, 'Listed Owner', '1961-05-06'],
    ]);
    $member = User::factory()->create(['name' => 'Tomas Buhalteris', 'current_team_id' => $team->id]);
    $team->users()->attach($member, ['role' => 'editor']);
    $account = Account::factory()->create(['user_uuid' => $member->uuid, 'team_id' => $team->id]);
    app(IbanAllocator::class)->forAccount($account);

    expect(app(CustomerScreening::class)->status($member))->toBe(CustomerScreening::BLOCKED);
});

it('keeps SEPA closed to a business until an operator has checked its details', function (): void {
    config(['sepa.identity_check_required' => true]);
    [$owner, $team] = sepaBusiness();
    $check = app(SepaIdentityCheck::class);

    expect($check->businessReady($owner))->toBeFalse();

    $business = app(SepaBusinessCustomers::class);
    $business->saveDetails($this->admin, $team, 'UAB Pavyzdys', '305123456', 'LT');
    $business->addPerson($this->admin, $team, SepaBusinessPerson::REPRESENTATIVE, 'Rasa Steponaviciute', '1980-02-03', null, 'LT');
    $business->markChecked($this->admin, $team);
    expect($check->businessReady($owner))->toBeFalse();

    $business->addPerson($this->admin, $team, SepaBusinessPerson::BENEFICIAL_OWNER, 'Rasa Steponaviciute', '1980-02-03', '100', 'LT');
    expect($check->businessReady($owner))->toBeFalse();

    $business->markChecked($this->admin, $team);
    expect($check->businessReady($owner))->toBeTrue()
        ->and($check->businessReady(User::factory()->create()))->toBeTrue();
});

it('freezes the accounts of the business when the hit is confirmed', function (): void {
    [$owner, $team] = sepaBusiness();
    sepaBusinessDetails($this->admin, $team, 'UAB Pavyzdys', [[SepaBusinessPerson::BENEFICIAL_OWNER, 'Listed Owner', '1961-05-06']]);
    $member = User::factory()->create(['current_team_id' => $team->id]);
    $team->users()->attach($member, ['role' => 'editor']);
    $memberAccount = Account::factory()->create(['user_uuid' => $member->uuid, 'team_id' => $team->id]);
    app(CustomerScreening::class)->screen($owner);

    $this->artisan('sepa:customer-hit', ['user' => $owner->uuid, 'decision' => 'confirmed', '--note' => 'The owner is the listed person.', '--operator-email' => $this->admin->email])->assertSuccessful();

    expect($memberAccount->fresh()?->frozen)->toBeTrue();
});

it('counts the money on every account of the business in the report', function (): void {
    [$owner, $team] = sepaBusiness();
    $member = User::factory()->create(['current_team_id' => $team->id]);
    $memberAccount = Account::factory()->create(['user_uuid' => $member->uuid, 'team_id' => $team->id]);
    Asset::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    LedgerBalances::seed($memberAccount->uuid, 'EUR', 12_345);

    $balances = app(SanctionsReports::class)->balances($owner->id);

    expect(collect($balances)->firstWhere('what', $memberAccount->uuid)['amount'] ?? null)->toBe('123.45');
});

it('describes the business and the person who hit in the evidence pack', function (): void {
    Notification::fake();
    [$owner, $team] = sepaBusiness();
    sepaBusinessDetails($this->admin, $team, 'UAB Pavyzdys', [
        [SepaBusinessPerson::MANAGER, 'Rasa Steponaviciute', '1980-02-03'],
        [SepaBusinessPerson::BENEFICIAL_OWNER, 'Listed Owner', '1961-05-06'],
    ]);
    $member = User::factory()->create(['current_team_id' => $team->id]);
    $memberIban = app(IbanAllocator::class)->forAccount(Account::factory()->create(['user_uuid' => $member->uuid, 'team_id' => $team->id]));
    app(CustomerScreening::class)->screen($owner);
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();
    $officer = User::factory()->create();
    $officer->assignRole('admin');
    $officer->assignRole('compliance_officer');

    $pack = app(SanctionsReportPack::class)->build(SepaSanctionsReport::query()->sole(), $officer);

    expect($pack)->toContain('The customer owns the business UAB Pavyzdys, with the registration number 305123456, registered in Lithuania.')
        ->toContain('The name that hit is Listed Owner, the beneficial owner of UAB Pavyzdys, born on 6 May 1961.')
        ->toContain('The persons of the business screened with its owner are these.')
        ->toContain('Rasa Steponaviciute, the manager, born on 3 February 1980.')
        ->toContain('held by one of its members, has the IBAN ' . $memberIban->value() . '.')
        ->toContain('Listed Owner, the beneficial owner with a 60 percent share, born on 6 May 1961.');
});

it('says that an entry by hand hit without naming the Official Journal for another list', function (): void {
    Notification::fake();
    $user = User::factory()->create(['name' => 'Petras Pavyzdinis']);
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    app(IbanAllocator::class)->forAccount($account);
    app(ManualDesignations::class)->add($this->admin, SepaSanctionsDesignation::PERSON, ['Petras Pavyzdinis'], null, 'Government Resolution No. 770 of 14 October 2026', null, SepaSanctionsDesignation::NATIONAL_LIST);
    app(CustomerScreening::class)->screen($user);
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();
    $officer = User::factory()->create();
    $officer->assignRole('admin');
    $officer->assignRole('compliance_officer');

    $pack = app(SanctionsReportPack::class)->build(SepaSanctionsReport::query()->sole(), $officer);

    expect($pack)->toContain('matched a designation that an operator entered by hand.')
        ->and(str_contains($pack, 'Official Journal'))->toBeFalse();
});

it('says in the customer copy of the records that a person of the business was checked', function (): void {
    Notification::fake();
    config(['compliance-certification.gdpr.dpo_email' => 'dpo@bank.example.test']);
    [$owner, $team] = sepaBusiness();
    sepaBusinessDetails($this->admin, $team, 'UAB Pavyzdys', [[SepaBusinessPerson::BENEFICIAL_OWNER, 'Listed Owner', '1961-05-06']]);
    app(CustomerScreening::class)->screen($owner);
    $this->artisan('sepa:customer-hit', ['user' => $owner->uuid, 'decision' => 'confirmed', '--note' => 'The owner is the listed person.', '--operator-email' => $this->admin->email])->assertSuccessful();
    $dpo = User::factory()->create();
    $dpo->assignRole('admin');
    $dpo->assignRole('data_protection_officer');
    $officer = User::factory()->create();
    $officer->assignRole('admin');
    $officer->assignRole('compliance_officer');

    $requests = app(SepaAccessRequests::class);
    $request = $requests->open($dpo, $owner, now()->toDateString(), null);
    $requests->propose($request, $dpo, SepaAccessRequest::SHOW_ALL, 'Nothing was reported for this customer.');
    $requests->agree($request, $officer, '');
    $copy = json_decode($requests->customerCopy($request->refresh(), $dpo), true);

    expect($copy['screening']['name_checked'])->toBe('the name of a person of your business');
});

function sepaBusinessAdminPage(): void
{
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus(true);
}

it('lets an operator enter the company details on the admin page', function (): void {
    [, $team] = sepaBusiness();
    $plain = Team::factory()->create(['user_id' => User::factory()->create()->id, 'personal_team' => true, 'is_business_organization' => false]);
    sepaBusinessAdminPage();
    $this->actingAs($this->admin);

    Livewire::test(ListSepaBusinessCustomers::class)
        ->assertCanSeeTableRecords([$team])
        ->assertCanNotSeeTableRecords([$plain])
        ->callTableAction('details', $team, data: ['legal_name' => 'UAB Pavyzdys', 'registration_number' => '305123456', 'country' => 'Lithuania'])
        ->assertNotified('Enter the country as its two-letter code, such as LT.')
        ->callTableAction('details', $team, data: ['legal_name' => 'UAB Pavyzdys', 'registration_number' => '305123456', 'country' => 'LT'])
        ->assertSee('UAB Pavyzdys');

    expect(SepaBusinessCustomers::profile($team)?->country)->toBe('LT');
});

it('lets an operator add, check and remove the persons of a business on the admin page', function (): void {
    [, $team] = sepaBusiness();
    app(SepaBusinessCustomers::class)->saveDetails($this->admin, $team, 'UAB Pavyzdys', '305123456', 'LT');
    sepaBusinessAdminPage();
    $this->actingAs($this->admin);

    Livewire::test(ListSepaBusinessCustomers::class)
        ->callTableAction('add_person', $team, data: ['role' => SepaBusinessPerson::MANAGER, 'name' => 'Rasa Steponaviciute', 'birth_date' => '1980-02-03', 'ownership_percent' => null, 'country' => 'LT'])
        ->callTableAction('checked', $team);

    expect(SepaBusinessCustomers::ready($team))->toBeTrue();
    $person = SepaBusinessPerson::query()->sole();

    Livewire::test(ListSepaBusinessCustomers::class)
        ->callTableAction('remove_person', $team, data: ['person' => $person->uuid]);

    expect($person->refresh()->removed_at)->not->toBeNull()
        ->and(SepaBusinessCustomers::ready($team))->toBeFalse();
});

it('screens the owner every day when only a member holds the SEPA account of the business', function (): void {
    $owner = User::factory()->create(['name' => 'Rasa Steponaviciute']);
    $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => true, 'is_business_organization' => true]);
    $member = User::factory()->create(['current_team_id' => $team->id]);
    $team->users()->attach($member, ['role' => 'editor']);
    app(IbanAllocator::class)->forAccount(Account::factory()->create(['user_uuid' => $member->uuid, 'team_id' => $team->id]));
    sepaBusinessDetails($this->admin, $team, 'UAB Pavyzdys', [[SepaBusinessPerson::BENEFICIAL_OWNER, 'Listed Owner', '1961-05-06']]);
    SepaCustomerScreening::query()->delete();

    $this->artisan('sepa:screen-customers')->assertSuccessful();

    expect(SepaCustomerScreening::query()->where('user_id', $owner->id)->value('status'))->toBe(SepaCustomerScreening::HIT);
});

it('says in the evidence pack when the company name itself hit', function (): void {
    Notification::fake();
    [$owner, $team] = sepaBusiness();
    sepaBusinessDetails($this->admin, $team, 'UAB Listed Trading', [[SepaBusinessPerson::MANAGER, 'Rasa Steponaviciute', '1980-02-03']]);
    app(CustomerScreening::class)->screen($owner);
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();
    $officer = User::factory()->create();
    $officer->assignRole('admin');
    $officer->assignRole('compliance_officer');

    $pack = app(SanctionsReportPack::class)->build(SepaSanctionsReport::query()->sole(), $officer);

    expect($pack)->toContain('The name that hit is the company name UAB Listed Trading.')
        ->and(str_contains($pack, 'the company name of'))->toBeFalse();
});

it('treats money for a member account of a confirmed business like money for the confirmed customer', function (): void {
    Notification::fake();
    [$owner, $team] = sepaBusiness();
    sepaBusinessDetails($this->admin, $team, 'UAB Pavyzdys', [[SepaBusinessPerson::BENEFICIAL_OWNER, 'Listed Owner', '1961-05-06']]);
    $member = User::factory()->create(['name' => 'Jonas Jonaitis', 'current_team_id' => $team->id]);
    $team->users()->attach($member, ['role' => 'editor']);
    $memberAccount = Account::factory()->create(['user_uuid' => $member->uuid, 'team_id' => $team->id]);
    $iban = app(IbanAllocator::class)->forAccount($memberAccount);
    $officer = User::factory()->create();
    $officer->assignRole('admin');
    $officer->assignRole('compliance_officer');
    app(CustomerScreening::class)->screen($owner);
    app(CustomerScreening::class)->decide($owner, 'confirmed', $officer, 'The owner is the listed person.');
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();

    app(SimulatorTransport::class)->deliverIncoming('Some Payer', Iban::fromString('DE89370400440532013000'), $iban, '30.00', null, SepaScheme::Sct);
    app(SimulatorTransport::class)->runCycle();
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();

    $credit = SepaSanctionsReport::query()->where('kind', SepaSanctionsReport::KIND_FROZEN_CREDIT)->sole();
    $pack = app(SanctionsReportPack::class)->build($credit, $officer);

    expect($pack)->toContain('LISTED OWNER')
        ->toContain('The customer holds an account of the business UAB Pavyzdys.')
        ->toContain('The owner of the business, ' . $owner->name . ', is the customer that matched the list. Their customer number is ' . $owner->uuid . '.')
        ->toContain('has the IBAN ' . $iban->value());
});

it('asks for a new check after the details of a checked business change', function (): void {
    [, $team] = sepaBusiness();
    sepaBusinessDetails($this->admin, $team, 'UAB Pavyzdys', [[SepaBusinessPerson::MANAGER, 'Rasa Steponaviciute', '1980-02-03']]);
    expect(SepaBusinessCustomers::ready($team))->toBeTrue();
    $business = app(SepaBusinessCustomers::class);

    $business->saveDetails($this->admin, $team, 'UAB Kitas Pavadinimas', '305123456', 'LT');
    expect(SepaBusinessCustomers::ready($team))->toBeFalse();

    $business->markChecked($this->admin, $team);
    $business->addPerson($this->admin, $team, SepaBusinessPerson::REPRESENTATIVE, 'Jonas Jonaitis', null, null, 'LT');
    expect(SepaBusinessCustomers::ready($team))->toBeFalse();

    $business->markChecked($this->admin, $team);
    $business->removePerson($this->admin, SepaBusinessPerson::query()->where('name', 'Jonas Jonaitis')->sole());
    expect(SepaBusinessCustomers::ready($team))->toBeFalse();
});

it('refuses a share of ownership that is not a plain number', function (string $share): void {
    [, $team] = sepaBusiness();
    app(SepaBusinessCustomers::class)->saveDetails($this->admin, $team, 'UAB Pavyzdys', null, 'LT');

    expect(fn () => app(SepaBusinessCustomers::class)->addPerson($this->admin, $team, SepaBusinessPerson::BENEFICIAL_OWNER, 'Rasa Steponaviciute', null, $share, 'LT'))
        ->toThrow(SepaOperatorRefused::class, 'Enter the share of ownership as a number above 0 and up to 100.');
})->with(['1e2', ' 0x1A', '101', '0', '-5', '12.345']);

it('does not let a cleared name of the owner cover a person of the business with the same name', function (): void {
    config(['sepa.screening.simulated_names' => ['IVAN PETROV']]);
    [$owner, $team] = sepaBusiness('Ivan Petrov');
    $screening = app(CustomerScreening::class);
    expect($screening->screen($owner)->status)->toBe(SepaCustomerScreening::HIT);
    $screening->decide($owner, 'cleared', $this->admin, 'The customer is not the listed person.');
    expect($screening->status($owner))->toBe(CustomerScreening::CLEAR);

    app(SepaBusinessCustomers::class)->saveDetails($this->admin, $team, 'UAB Pavyzdys', null, 'LT');
    app(SepaBusinessCustomers::class)->addPerson($this->admin, $team, SepaBusinessPerson::MANAGER, 'Ivan Petrov', null, null, 'RU');

    expect(SepaCustomerScreening::query()->where('user_id', $owner->id)->value('status'))->toBe(SepaCustomerScreening::HIT)
        ->and(SepaCustomerScreening::query()->where('user_id', $owner->id)->value('subject_source'))->toBe(CustomerScreening::SOURCE_BUSINESS_PERSON);
});
