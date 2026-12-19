<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Sepa\Contracts\SepaScreening;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Jobs\ScreenSepaCustomers;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaSanctionsDesignation;
use App\Domain\Sepa\Models\SepaScreeningRun;
use App\Domain\Sepa\Screening\EuSanctionsListImporter;
use App\Domain\Sepa\Screening\ListEntryFingerprints;
use App\Domain\Sepa\Screening\ManualDesignations;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Filament\Admin\Resources\SepaSanctionsDesignationResource\Pages\ListSepaSanctionsDesignations;
use App\Models\User;
use App\Notifications\SepaOnCallPage;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * Step 5a of the sanctions work (legal review of 2026-12-18, point M6): the
 * person on call is paged at the first failed list import, a list older than
 * 25 hours is not used, the list is imported every hour, and an operator can
 * enter a new designation from the Official Journal by hand.
 */

beforeEach(function (): void {
    config([
        'cache.default'                  => 'array',
        'sepa.enabled'                   => true,
        'sepa.transport'                 => 'simulator',
        'sepa.participant_bic'           => 'FINALT21XXX',
        'sepa.bank_code'                 => '12345',
        'sepa.screening.provider'        => 'eu',
        'sepa.screening.eu.url'          => 'https://lists.example.test/eu.xml',
        'sepa.screening.eu.min_entities' => 1,
        'sepa.on_call.email'             => 'oncall@example.test',
    ]);
    Notification::fake();
    app(EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));
    $this->admin = User::factory()->create(['email' => 'admin@example.test']);
    $this->admin->assignRole('admin');
    $this->officer = User::factory()->create(['email' => 'officer@example.test']);
    $this->officer->assignRole('admin');
    $this->officer->assignRole('compliance_officer');
});

/**
 * @return list<string>
 */
function freshPages(): array
{
    $texts = [];
    try {
        Notification::assertSentOnDemand(SepaOnCallPage::class, function (SepaOnCallPage $page, array $channels, AnonymousNotifiable $notifiable) use (&$texts): bool {
            $texts[] = $page->text;

            return true;
        });
    } catch (PHPUnit\Framework\AssertionFailedError) {
        return [];
    }

    return $texts;
}

function freshScreen(string $name, ?string $remittance = null, ?string $birthDate = null): ScreeningResult
{
    return app(SepaScreening::class)->screen(new ScreeningSubject('incoming', $name, 'DE89370400440532013000', 4000, $remittance, $birthDate));
}

function freshDesignation(User $operator): SepaSanctionsDesignation
{
    return app(ManualDesignations::class)->add(
        $operator,
        'person',
        ['Ivan Newlisted Sidorov', 'Ivan Sidorov'],
        '1975-02-03',
        'Council Implementing Regulation (EU) 2026/9999 of 19 December 2026',
        'Published in the Official Journal this morning.',
    );
}

function freshCustomer(string $name): User
{
    $user = User::factory()->create(['name' => $name]);
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    app(IbanAllocator::class)->forAccount($account);

    return $user;
}

describe('the list import', function (): void {
    it('pages the person on call at the first failed import, and not again while it keeps failing', function (): void {
        Http::fake(['lists.example.test/*' => Http::response('', 503)]);

        $this->artisan('sepa:sanctions-import')->assertFailed();
        $this->artisan('sepa:sanctions-import')->assertFailed();

        $pages = freshPages();
        expect($pages)->toHaveCount(1)
            ->and($pages[0])->toContain('The import of the European Union sanctions list failed.')
            ->and($pages[0])->toContain('every SEPA payment stops');
    });

    it('pages again once the list is too old to use', function (): void {
        Http::fake(['lists.example.test/*' => Http::response('', 503)]);
        $this->artisan('sepa:sanctions-import')->assertFailed();

        $this->travel(26)->hours();
        $this->artisan('sepa:sanctions-import')->assertFailed();
        $this->artisan('sepa:sanctions-import')->assertFailed();

        $pages = freshPages();
        expect($pages)->toHaveCount(2)
            ->and($pages[1])->toContain('The European Union sanctions list is too old to use, so every SEPA payment stops.');
    });

    it('pages again at the next failure after an import worked', function (): void {
        Http::fake(['lists.example.test/*' => Http::sequence()
            ->push('', 503)
            ->push((string) file_get_contents(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml')), 200)
            ->push('', 503)]);

        $this->artisan('sepa:sanctions-import')->assertFailed();
        $this->artisan('sepa:sanctions-import')->assertSuccessful();
        $this->artisan('sepa:sanctions-import')->assertFailed();

        expect(freshPages())->toHaveCount(2);
    });

    it('does not use a list older than 25 hours', function (): void {
        expect(config('sepa.screening.eu.max_age_hours'))->toBe(25);

        $this->travel(24)->hours();
        expect(freshScreen('Ona Onaite')->outcome)->toBe(ScreeningResult::CLEAR);

        $this->travel(2)->hours();
        expect(freshScreen('Ona Onaite')->outcome)->toBe(ScreeningResult::UNAVAILABLE);
    });

    it('imports the list every hour', function (): void {
        $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'sepa:sanctions-import'));

        expect($event)->toBeInstanceOf(Event::class);
        assert($event instanceof Event);
        expect($event->expression)->toBe('0 * * * *');
    });
});

describe('a designation entered by hand', function (): void {
    it('hits a payment party with a name of the entry, unless the birth date rules it out', function (): void {
        expect(freshScreen('Sidorov Ivan')->outcome)->toBe(ScreeningResult::CLEAR);

        $designation = freshDesignation($this->admin);

        $hit = freshScreen('Sidorov Ivan');
        expect($hit->outcome)->toBe(ScreeningResult::HIT)
            ->and($hit->listName)->toBe('Designation entered by hand')
            ->and($hit->entityKey)->toBe('manual:' . $designation->uuid)
            ->and(freshScreen('Ivan Sidorov', null, '1980-01-01')->outcome)->toBe(ScreeningResult::CLEAR)
            ->and(freshScreen('Ivan Sidorov', null, '1975-02-03')->outcome)->toBe(ScreeningResult::HIT)
            ->and(AuditLog::query()->where('action', 'sepa.designation_added')->count())->toBe(1);
    });

    it('hits a name of the entry in the payment purpose text', function (): void {
        freshDesignation($this->admin);

        $hit = freshScreen('Ona Onaite', 'Payment for Ivan Newlisted Sidorov');
        expect($hit->outcome)->toBe(ScreeningResult::HIT)
            ->and($hit->via)->toBe('remittance');
    });

    it('stays unavailable while the European Union list is too old', function (): void {
        freshDesignation($this->admin);
        $this->travel(26)->hours();

        expect(freshScreen('Ivan Sidorov')->outcome)->toBe(ScreeningResult::UNAVAILABLE);
    });

    it('checks every customer at once, so a customer with that name is stopped', function (): void {
        $customer = freshCustomer('Ivan Sidorov');
        app(CustomerScreening::class)->screenAll();
        expect(SepaCustomerScreening::query()->where('user_id', $customer->id)->value('status'))->toBe(SepaCustomerScreening::CLEAR);
        $before = app(CustomerScreening::class)->listRef();

        freshDesignation($this->admin);

        expect(SepaCustomerScreening::query()->where('user_id', $customer->id)->value('status'))->toBe(SepaCustomerScreening::HIT)
            ->and(SepaScreeningRun::query()->where('trigger', 'manual_designation')->count())->toBe(1)
            ->and(app(CustomerScreening::class)->listRef())->not->toBe($before);
    });

    it('queues the customer check as a job that can be stored', function (): void {
        $job = unserialize(serialize(new ScreenSepaCustomers('manual_designation')));

        expect($job)->toBeInstanceOf(ScreenSepaCustomers::class)
            ->and($job->trigger)->toBe('manual_designation');
    });

    it('is retired only by a compliance officer with a note, and then hits nothing', function (): void {
        $designation = freshDesignation($this->admin);

        expect(fn () => app(ManualDesignations::class)->retire($designation, $this->admin, 'On the EU list now.'))
            ->toThrow(SepaOperatorRefused::class, 'compliance officer');
        expect(fn () => app(ManualDesignations::class)->retire($designation, $this->officer, ' '))
            ->toThrow(SepaOperatorRefused::class, 'note');

        app(ManualDesignations::class)->retire($designation, $this->officer, 'The European Union list carries it now.');

        expect(freshScreen('Ivan Sidorov')->outcome)->toBe(ScreeningResult::CLEAR)
            ->and($designation->refresh()->retired_by)->toBe($this->officer->id)
            ->and(AuditLog::query()->where('action', 'sepa.designation_retired')->count())->toBe(1);
    });

    it('refuses an entry without a name or a reference, or with a birth date it cannot read', function (): void {
        $add = fn (array $names, string $birth, string $reference) => app(ManualDesignations::class)->add($this->admin, 'person', array_values(array_map('strval', $names)), $birth, $reference, null);

        expect(fn () => $add([' '], '', 'OJ L 2026/9999'))->toThrow(SepaOperatorRefused::class, 'name')
            ->and(fn () => $add(['Ivan Sidorov'], '', ' '))->toThrow(SepaOperatorRefused::class, 'Official Journal')
            ->and(fn () => $add(['Ivan Sidorov'], 'soon', 'OJ L 2026/9999'))->toThrow(SepaOperatorRefused::class, 'birth date');
        expect(SepaSanctionsDesignation::query()->count())->toBe(0);
    });

    it('has a fingerprint while it is in force, so clearances against it are reviewed', function (): void {
        $designation = freshDesignation($this->admin);

        expect(app(ListEntryFingerprints::class)->for('manual:' . $designation->uuid))->toBeString();

        app(ManualDesignations::class)->retire($designation, $this->officer, 'Entered by mistake.');
        expect(app(ListEntryFingerprints::class)->for('manual:' . $designation->uuid))->toBeNull();
    });

    it('is entered with sepa:designation add, which checks the customers before it returns', function (): void {
        $customer = freshCustomer('Ivan Sidorov');

        $this->artisan('sepa:designation', [
            'action'           => 'add',
            '--name'           => ['Ivan Newlisted Sidorov', 'Ivan Sidorov'],
            '--type'           => 'person',
            '--birth-dates'    => '1975-02-03',
            '--reference'      => 'Council Implementing Regulation (EU) 2026/9999',
            '--operator-email' => 'admin@example.test',
        ])->expectsOutputToContain('Customers checked against the entry')->assertSuccessful();

        expect(SepaSanctionsDesignation::query()->count())->toBe(1)
            ->and(SepaCustomerScreening::query()->where('user_id', $customer->id)->value('status'))->toBe(SepaCustomerScreening::HIT);
    });
});

describe('the admin page', function (): void {
    beforeEach(function (): void {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setServingStatus(true);
    });

    it('lets an administrator enter a designation', function (): void {
        $this->actingAs($this->admin);

        Livewire::test(ListSepaSanctionsDesignations::class)
            ->callAction('add', data: [
                'subject_type' => 'person',
                'names'        => "Ivan Newlisted Sidorov\nIvan Sidorov",
                'birth_dates'  => '1975-02-03',
                'reference'    => 'Council Implementing Regulation (EU) 2026/9999',
                'note'         => 'Published this morning.',
            ])
            ->assertHasNoActionErrors();

        expect(SepaSanctionsDesignation::query()->sole()->names)->toBe(['Ivan Newlisted Sidorov', 'Ivan Sidorov']);
    });

    it('shows the retire action only to a compliance officer', function (): void {
        $designation = freshDesignation($this->admin);

        $this->actingAs($this->admin);
        Livewire::test(ListSepaSanctionsDesignations::class)->assertTableActionHidden('retire', $designation);

        $this->actingAs($this->officer);
        Livewire::test(ListSepaSanctionsDesignations::class)
            ->callTableAction('retire', $designation, data: ['note' => 'The European Union list carries it now.'])
            ->assertHasNoTableActionErrors();
        expect($designation->refresh()->retired_at)->not->toBeNull();
    });
});
