<?php

declare(strict_types=1);

use App\Domain\Sepa\Contracts\SepaScreening;
use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Domain\Sepa\Screening\EuSanctionsListImporter;
use App\Domain\Sepa\Screening\ListEntryFingerprints;
use App\Domain\Sepa\Screening\LtSanctionsListImporter;
use App\Domain\Sepa\Screening\SanctionsListsScreening;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Screening\UnSanctionsListImporter;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\SanctionsReportPack;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

/*
 * The "eu" provider screens against every configured imported list: the
 * European Union list, the United Nations Security Council list and the
 * list of the Financial Crime Investigation Service (legal review of
 * 2026-12-18, point M5). A hit on any list is a hit. Otherwise a list that
 * is missing or too old makes the answer "unavailable".
 */

beforeEach(function (): void {
    config([
        'cache.default'                  => 'array',
        'sepa.enabled'                   => true,
        'sepa.screening.provider'        => 'eu',
        'sepa.screening.lists'           => ['eu', 'un', 'lt'],
        'sepa.screening.eu.min_entities' => 1,
        'sepa.screening.un.min_entities' => 1,
    ]);
    app(EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));
    app(UnSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/un-sc-sample.xml'));
    app(LtSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/lt-fntt-sample.xml'));
});

function listsScreen(string $name, ?string $text = null, ?string $birthDate = null): ScreeningResult
{
    return app(SanctionsListsScreening::class)->screen(new ScreeningSubject('outgoing', $name, 'DE89370400440532013000', 4000, $text, birthDate: $birthDate));
}

it('hits a name on the United Nations list and names that list and entry', function (): void {
    $result = listsScreen('Karim Testani');

    expect($result->outcome)->toBe(ScreeningResult::HIT)
        ->and($result->listName)->toBe('United Nations Security Council consolidated list')
        ->and($result->matchedName)->toBe('KARIM TESTANI (QDi.901)')
        ->and($result->entityKey)->toBe('un:7000001');
});

it('hits a company on the list of the Financial Crime Investigation Service, also by its former name', function (): void {
    $result = listsScreen('UAB Pavyzdžių prekyba');

    expect($result->outcome)->toBe(ScreeningResult::HIT)
        ->and($result->listName)->toBe('Financial Crime Investigation Service list of companies controlled by sanctioned persons')
        ->and($result->entityKey)->toBe('lt:LTSL-900001')
        ->and(listsScreen('Testa Freight SIA')->entityKey)->toBe('lt:LTSL-900002');
});

it('hits a listed name in the payment purpose text of any list', function (): void {
    $result = listsScreen('Some Shop', 'invoice 12 for Example Trading Network');

    expect($result->outcome)->toBe(ScreeningResult::HIT)
        ->and($result->entityKey)->toBe('un:7100001')
        ->and($result->via)->toBe('remittance');
});

it('lets a weak name of the United Nations list hit only with the same words', function (): void {
    expect(listsScreen('Abu Testa')->outcome)->toBe(ScreeningResult::HIT)
        ->and(listsScreen('Abu Testas')->outcome)->toBe(ScreeningResult::CLEAR);
});

it('rules out a listed person by birth date but keeps one whose date cannot be read', function (): void {
    expect(listsScreen('Olga Examplova', birthDate: '1990-01-01')->outcome)->toBe(ScreeningResult::CLEAR)
        ->and(listsScreen('Olga Examplova', birthDate: '1971-06-01')->outcome)->toBe(ScreeningResult::HIT)
        ->and(listsScreen('Hassan Samplewala', birthDate: '1990-01-01')->outcome)->toBe(ScreeningResult::HIT);
});

it('answers unavailable when one list is too old and nothing hits, but still reports a hit', function (): void {
    SepaSanctionsList::query()->where('source', SepaSanctionsList::SOURCE_UN)->update(['checked_at' => now()->subHours(26)]);

    expect(listsScreen('Anna Ordinary')->outcome)->toBe(ScreeningResult::UNAVAILABLE)
        ->and(listsScreen('Ivan Testovich Petrenko')->outcome)->toBe(ScreeningResult::HIT)
        ->and(listsScreen('Karim Testani')->outcome)->toBe(ScreeningResult::UNAVAILABLE);
});

it('answers unavailable when a list was never imported, a list name is unknown or no list is configured', function (array $lists): void {
    SepaSanctionsList::query()->where('source', SepaSanctionsList::SOURCE_LT)->delete();
    config(['sepa.screening.lists' => $lists]);

    expect(listsScreen('Anna Ordinary')->outcome)->toBe(ScreeningResult::UNAVAILABLE);
})->with([
    'missing list' => [['eu', 'un', 'lt']],
    'unknown name' => [['eu', 'xx']],
    'no list'      => [[]],
]);

it('is the screening of the eu provider, with the entries by hand on top', function (): void {
    expect(app(SepaScreening::class)->screen(new ScreeningSubject('outgoing', 'Karim Testani', 'DE89370400440532013000', 4000, null))->entityKey)->toBe('un:7000001');
});

it('gives customers a list reference that changes with any list', function (): void {
    $before = app(CustomerScreening::class)->listRef();
    expect($before)->toContain('eu:900001|un:un-')->and($before)->toContain('|lt:lt-');

    $changed = tempnam(sys_get_temp_dir(), 'unlist');
    file_put_contents($changed, str_replace('OLGA', 'OLGA MARIA', (string) file_get_contents(base_path('tests/Fixtures/sepa/un-sc-sample.xml'))));
    app(UnSanctionsListImporter::class)->importFile($changed);

    expect(app(CustomerScreening::class)->listRef())->not->toBe($before);

    SepaSanctionsList::query()->where('source', SepaSanctionsList::SOURCE_LT)->update(['checked_at' => now()->subHours(26)]);
    expect(app(CustomerScreening::class)->listRef())->toBeNull();
});

it('gives entries of the new lists a fingerprint that changes with the entry', function (): void {
    $fingerprints = new ListEntryFingerprints();
    $before = $fingerprints->for('un:7000002');
    expect($before)->not->toBeNull()
        ->and($fingerprints->for('lt:LTSL-900001'))->not->toBeNull()
        ->and($fingerprints->for('lt:LTSL-900003'))->toBeNull();

    $changed = tempnam(sys_get_temp_dir(), 'unlist');
    file_put_contents($changed, str_replace('<FROM_YEAR>1970</FROM_YEAR>', '<FROM_YEAR>1969</FROM_YEAR>', (string) file_get_contents(base_path('tests/Fixtures/sepa/un-sc-sample.xml'))));
    app(UnSanctionsListImporter::class)->importFile($changed);

    expect((new ListEntryFingerprints())->for('un:7000002'))->not->toBe($before);
});

it('describes an entry of the United Nations list in the evidence pack', function (): void {
    Notification::fake();
    $officer = User::factory()->create();
    $officer->assignRole('admin');
    $officer->assignRole('compliance_officer');
    $customer = User::factory()->create(['name' => 'Karim Testani']);
    app(CustomerScreening::class)->screen($customer);
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();

    $pack = app(SanctionsReportPack::class)->build(SepaSanctionsReport::query()->sole(), $officer);

    expect($pack)->toContain('United Nations Security Council consolidated list')
        ->toContain('The entry\'s reference on the United Nations sanctions list is QDi.901.')
        ->toContain('The names on the entry are KARIM TESTANI; كريم تستاني; Karim Abdul Testani; Abu Testa.')
        ->toContain('The birth dates on the entry are 1 July 1966 and about 1968.');
});
