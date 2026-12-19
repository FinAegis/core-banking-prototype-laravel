<?php

declare(strict_types=1);

use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Screening\EuSanctionsListImporter;
use App\Domain\Sepa\Screening\SanctionsListsScreening;
use App\Domain\Sepa\Screening\ScreeningClearances;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Screening\SimulatedSepaScreening;
use App\Models\User;

/*
 * An operator may clear a false match (European Banking Authority guidelines
 * on restrictive measures: documented, and reviewed when the list or the
 * subject changes). A cleared entry covers one subject and one list entry.
 */

beforeEach(function (): void {
    config([
        'cache.default'                   => 'array',
        'sepa.screening.eu.min_entities'  => 1,
        'sepa.screening.eu.max_age_hours' => 48,
    ]);
});

function clearancesOperator(): User
{
    return User::factory()->create();
}

it('marks the hit with the key of the list entry', function (): void {
    app(EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));

    $result = app(SanctionsListsScreening::class)->screen(new ScreeningSubject('incoming', 'Ivan Testovich Petrenko', 'DE89370400440532013000', 100, null));

    expect($result->entityKey)->toBe('eu:9001');

    $simulated = (new SimulatedSepaScreening())->screen(new ScreeningSubject('incoming', 'Sanctioned Person', 'DE89370400440532013000', 100, null));
    expect($simulated->entityKey)->toBe('simulated:SANCTIONED PERSON');
});

it('lets a subject pass whose only match was cleared', function (): void {
    app(EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));
    $clearances = app(ScreeningClearances::class);
    $key = ScreeningClearances::counterpartyKey('DE89 3704 0044 0532 0130 00', 'Ivan Testovich Petrenko');
    $clearances->add(ScreeningClearances::COUNTERPARTY, $key, 'Ivan Testovich Petrenko', 'eu:9001', 'Ivan Testovich Petrenko (EU.9001.01)', 'Born 1990, the listed person in 1970.', clearancesOperator());

    $subject = new ScreeningSubject('incoming', 'Ivan Testovich Petrenko', 'DE89370400440532013000', 100, null, null, $clearances->keysFor($key));

    expect(app(SanctionsListsScreening::class)->screen($subject)->outcome)->toBe(ScreeningResult::CLEAR);
});

it('still hits another list entry after one was cleared', function (): void {
    config(['sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'PERSON']]);
    $clearances = app(ScreeningClearances::class);
    $key = ScreeningClearances::counterpartyKey('DE89370400440532013000', 'Sanctioned Person');
    $clearances->add(ScreeningClearances::COUNTERPARTY, $key, 'Sanctioned Person', 'simulated:SANCTIONED PERSON', 'SANCTIONED PERSON', 'Checked.', clearancesOperator());

    $result = (new SimulatedSepaScreening())->screen(new ScreeningSubject('incoming', 'Sanctioned Person', 'DE89370400440532013000', 100, null, null, $clearances->keysFor($key)));

    expect($result->outcome)->toBe(ScreeningResult::HIT)
        ->and($result->entityKey)->toBe('simulated:PERSON');
});

it('ignores a revoked entry and an entry for other subject details', function (): void {
    $clearances = app(ScreeningClearances::class);
    $key = ScreeningClearances::counterpartyKey('DE89370400440532013000', 'Sanctioned Person');
    $entry = $clearances->add(ScreeningClearances::COUNTERPARTY, $key, 'Sanctioned Person', 'simulated:SANCTIONED PERSON', 'SANCTIONED PERSON', 'Checked.', clearancesOperator());

    expect($clearances->keysFor(ScreeningClearances::counterpartyKey('DE89370400440532013000', 'Sanctioned Persons')))->toBe([])
        ->and($clearances->keysFor(ScreeningClearances::counterpartyKey('FR1420041010050500013M02606', 'Sanctioned Person')))->toBe([])
        ->and($clearances->keysFor($key))->toBe(['simulated:SANCTIONED PERSON']);

    $entry->forceFill(['revoked_at' => now()])->save();

    expect($clearances->keysFor($key))->toBe([]);
});

it('keys a customer by id, name and birth date', function (): void {
    $user = User::factory()->create(['name' => 'Ivan Petrenko']);

    $key = ScreeningClearances::customerKey($user, (string) $user->name, '1990-01-01');

    expect(ScreeningClearances::customerKey($user, (string) $user->name, '1990-01-01'))->toBe($key)
        ->and(ScreeningClearances::customerKey($user, (string) $user->name, null))->not->toBe($key);

    $user->forceFill(['name' => 'Ivan Petrenko Junior'])->save();
    expect(ScreeningClearances::customerKey($user, (string) $user->name, '1990-01-01'))->not->toBe($key);
});

it('adds the same clearance only once', function (): void {
    $clearances = app(ScreeningClearances::class);
    $key = ScreeningClearances::counterpartyKey('DE89370400440532013000', 'Sanctioned Person');
    $operator = clearancesOperator();

    $clearances->add(ScreeningClearances::COUNTERPARTY, $key, 'Sanctioned Person', 'simulated:SANCTIONED PERSON', 'SANCTIONED PERSON', 'Checked.', $operator);
    $clearances->add(ScreeningClearances::COUNTERPARTY, $key, 'Sanctioned Person', 'simulated:SANCTIONED PERSON', 'SANCTIONED PERSON', 'Checked again.', $operator);

    expect(SepaScreeningClearance::query()->count())->toBe(1);
});
