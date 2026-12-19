<?php

declare(strict_types=1);

use App\Domain\Sepa\Contracts\SepaScreening;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaSanctionsDesignation;
use App\Domain\Sepa\Screening\ManualDesignations;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Filament\Admin\Resources\SepaSanctionsDesignationResource;
use App\Filament\Admin\Resources\SepaSanctionsDesignationResource\Pages\ListSepaSanctionsDesignations;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * Step 5c of the sanctions work (legal review of 2026-12-18, point M5): the
 * Lithuanian national list and the terrorism list of the Financial Crime
 * Investigation Service are not published as files, so their people are
 * entered by hand, and the entry says which list it comes from.
 */

beforeEach(function (): void {
    config([
        'cache.default'           => 'array',
        'sepa.enabled'            => true,
        'sepa.screening.provider' => 'simulated',
    ]);
    $this->admin = User::factory()->create(['email' => 'admin@example.test']);
    $this->admin->assignRole('admin');
});

function sourceEntry(User $admin): SepaSanctionsDesignation
{
    return app(ManualDesignations::class)->add($admin, SepaSanctionsDesignation::PERSON, ['Petras Pavyzdinis'], '1964-04-21', 'Government Resolution No. 770 of 14 October 2026', null, SepaSanctionsDesignation::NATIONAL_LIST);
}

it('names the list an entry by hand comes from when it hits', function (): void {
    $entry = sourceEntry($this->admin);

    $hit = app(SepaScreening::class)->screen(new ScreeningSubject('outgoing', 'Petras Pavyzdinis', 'DE89370400440532013000', 100, null));

    expect($entry->source)->toBe('lt_national')
        ->and($hit->outcome)->toBe(ScreeningResult::HIT)
        ->and($hit->listName)->toBe('Lithuanian national sanctions list, entered by hand')
        ->and($hit->matchedName)->toBe('Petras Pavyzdinis (Government Resolution No. 770 of 14 October 2026)');
});

it('says in the evidence lines where the entry was published', function (): void {
    $entry = sourceEntry($this->admin);

    expect(ManualDesignations::describe($entry->uuid))
        ->toContain('The entry was entered by hand from the Lithuanian national sanctions list on ' . now()->setTimezone('Europe/Vilnius')->format('j F Y') . '.')
        ->toContain('The reference of the designation is Government Resolution No. 770 of 14 October 2026.')
        ->toContain('The birth dates on the entry are 21 April 1964.');
});

it('tells when to retire an entry by the list it comes from', function (): void {
    $national = sourceEntry($this->admin);
    $journal = app(ManualDesignations::class)->add($this->admin, SepaSanctionsDesignation::PERSON, ['Jonas Pavyzdinis'], null, 'OJ L 2026/1', null);

    $nationalText = SepaSanctionsDesignationResource::retireText($national);
    expect($nationalText)->toContain('Retire it when the person is taken off the Lithuanian national sanctions list, or when it was entered by mistake.')
        ->and(str_contains($nationalText, 'European Union'))->toBeFalse()
        ->and(SepaSanctionsDesignationResource::retireText($journal))
        ->toContain('Retire it once the European Union list carries the designation, or when it was entered by mistake.');
});

it('refuses an unknown list', function (): void {
    expect(fn () => app(ManualDesignations::class)->add($this->admin, SepaSanctionsDesignation::PERSON, ['Petras Pavyzdinis'], null, 'Resolution', null, 'somewhere'))
        ->toThrow(SepaOperatorRefused::class, 'Choose the list');
});

it('takes the list with sepa:designation add and shows it in the list', function (): void {
    $this->artisan('sepa:designation', [
        'action'           => 'add',
        '--name'           => ['Petras Pavyzdinis'],
        '--source'         => 'fntt_terrorism',
        '--reference'      => 'Order No. V-900 of the Financial Crime Investigation Service',
        '--operator-email' => 'admin@example.test',
    ])->assertSuccessful();

    expect(SepaSanctionsDesignation::query()->sole()->source)->toBe('fntt_terrorism');
    $this->artisan('sepa:designation', ['action' => 'list'])->expectsOutputToContain('terrorism list of the Financial Crime Investigation Service')->assertSuccessful();
});

it('lets an administrator choose the list on the admin page', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus(true);
    $this->actingAs($this->admin);

    Livewire::test(ListSepaSanctionsDesignations::class)
        ->callAction('add', data: [
            'source'       => 'lt_national',
            'subject_type' => 'person',
            'names'        => 'Petras Pavyzdinis',
            'birth_dates'  => '1964-04-21',
            'reference'    => 'Government Resolution No. 770 of 14 October 2026',
        ])
        ->assertHasNoActionErrors();

    expect(SepaSanctionsDesignation::query()->sole()->source)->toBe('lt_national');
    Livewire::test(ListSepaSanctionsDesignations::class)->assertSee('Lithuanian national sanctions list');
});
