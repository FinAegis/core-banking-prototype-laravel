<?php

declare(strict_types=1);

use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaSanctionsName;
use App\Domain\Sepa\Models\SepaScreeningRun;
use App\Domain\Sepa\Screening\LtSanctionsListImporter;
use App\Domain\Sepa\Screening\SanctionsListsScreening;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Screening\UnSanctionsListImporter;
use App\Notifications\SepaOnCallPage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/*
 * The United Nations Security Council list and the list of the Lithuanian
 * Financial Crime Investigation Service are imported like the European
 * Union list: a new version becomes active only after the whole file was
 * read, and a broken download never replaces the active list (legal review
 * of 2026-12-18, point M5).
 */

function otherListScreen(string $list, string $name): ScreeningResult
{
    config(['sepa.enabled' => true, 'sepa.screening.provider' => 'eu', 'sepa.screening.lists' => [$list]]);

    return app(SanctionsListsScreening::class)->screen(new ScreeningSubject('outgoing', $name, 'DE89370400440532013000', 4000, null));
}

function otherListCopy(string $fixture, callable $change): string
{
    $path = tempnam(sys_get_temp_dir(), 'sepalist');
    file_put_contents($path, (string) $change((string) file_get_contents(base_path("tests/Fixtures/sepa/{$fixture}"))));

    return $path;
}

beforeEach(function () {
    config(['cache.default' => 'array', 'sepa.screening.un.min_entities' => 1]);
});

describe('the United Nations list', function () {
    it('imports people and entities with their names, references and dates', function () {
        expect(app(UnSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/un-sc-sample.xml')))->toBe('imported');

        $list = SepaSanctionsList::active(SepaSanctionsList::SOURCE_UN);
        assert($list instanceof SepaSanctionsList);
        expect($list->entity_count)->toBe(4)
            ->and($list->generated_at?->toDateString())->toBe('2026-12-19')
            ->and($list->checked_at)->not->toBeNull();

        $names = SepaSanctionsName::query()->where('list_id', $list->id)->where('entity_id', '7000001')->get()->keyBy('whole_name');
        expect($names->keys()->sort()->values()->all())->toBe(['Abu Testa', 'KARIM TESTANI', 'Karim Abdul Testani', 'كريم تستاني'])
            ->and($names['KARIM TESTANI']->strong)->toBeTrue()
            ->and($names['KARIM TESTANI']->eu_reference)->toBe('QDi.901')
            ->and($names['KARIM TESTANI']->subject_type)->toBe('person')
            ->and($names['KARIM TESTANI']->birth_dates)->toBe('1966-07-01,~1968')
            ->and($names['KARIM TESTANI']->amended_on?->toDateString())->toBe('2020-11-24')
            ->and($names['Karim Abdul Testani']->strong)->toBeTrue()
            ->and($names['Abu Testa']->strong)->toBeFalse()
            ->and($names['كريم تستاني']->strong)->toBeFalse();

        $olga = SepaSanctionsName::query()->where('list_id', $list->id)->where('entity_id', '7000002')->sole();
        expect($olga->birth_dates)->toBe('1970..1972')
            ->and($olga->amended_on?->toDateString())->toBe('2016-03-02');

        expect(SepaSanctionsName::query()->where('list_id', $list->id)->where('entity_id', '7000003')->value('birth_dates'))->toBe('?');

        $entity = SepaSanctionsName::query()->where('list_id', $list->id)->where('entity_id', '7100001')->get()->keyBy('whole_name');
        expect($entity->keys()->sort()->values()->all())->toBe(['ETN', 'EXAMPLE TRADING NETWORK', 'Old Example Traders'])
            ->and($entity['EXAMPLE TRADING NETWORK']->subject_type)->toBe('enterprise')
            ->and($entity['Old Example Traders']->strong)->toBeTrue();
    });

    it('keeps the version when only the date of the file changed', function () {
        $importer = app(UnSanctionsListImporter::class);
        $importer->importFile(base_path('tests/Fixtures/sepa/un-sc-sample.xml'));
        $first = SepaSanctionsList::active(SepaSanctionsList::SOURCE_UN);
        $this->travel(2)->hours();

        $next = otherListCopy('un-sc-sample.xml', fn (string $xml): string => str_replace('2026-12-19T00:00:03.414Z', '2026-12-20T00:00:02.000Z', $xml));
        expect($importer->importFile($next))->toBe('unchanged');

        $active = SepaSanctionsList::active(SepaSanctionsList::SOURCE_UN);
        assert($active instanceof SepaSanctionsList && $first instanceof SepaSanctionsList && $first->checked_at !== null);
        expect($active->id)->toBe($first->id)
            ->and($active->checked_at?->gt($first->checked_at))->toBeTrue();

        $changed = otherListCopy('un-sc-sample.xml', fn (string $xml): string => str_replace('OLGA', 'OLGA MARIA', $xml));
        expect($importer->importFile($changed))->toBe('imported')
            ->and(SepaSanctionsList::active(SepaSanctionsList::SOURCE_UN)?->id)->not->toBe($first->id);
    });

    it('refuses a file that is not the list, is cut off or holds too few entries, and keeps the active list', function () {
        $importer = app(UnSanctionsListImporter::class);
        $importer->importFile(base_path('tests/Fixtures/sepa/un-sc-sample.xml'));
        $active = SepaSanctionsList::active(SepaSanctionsList::SOURCE_UN);

        $wrong = otherListCopy('eu-fsf-sample.xml', fn (string $xml): string => $xml);
        expect(fn () => $importer->importFile($wrong))->toThrow(RuntimeException::class, 'not the United Nations');

        $cut = otherListCopy('un-sc-sample.xml', fn (string $xml): string => substr($xml, 0, (int) strpos($xml, '<ENTITIES>')));
        expect(fn () => $importer->importFile($cut))->toThrow(RuntimeException::class, 'broken or incomplete');

        config(['sepa.screening.un.min_entities' => 500]);
        expect(fn () => $importer->importFile(base_path('tests/Fixtures/sepa/un-sc-sample.xml')))->toThrow(RuntimeException::class, 'too few');

        expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_UN)?->id)->toBe($active?->id);
    });

    it('downloads the file from the configured address', function () {
        config(['sepa.screening.un.url' => 'https://lists.example.invalid/un.xml']);
        Http::fake(['lists.example.invalid/*' => Http::response((string) file_get_contents(base_path('tests/Fixtures/sepa/un-sc-sample.xml')))]);

        expect(app(UnSanctionsListImporter::class)->importFromUrl())->toBe('imported');
    });

    it('reads names joined by a semicolon and acronyms in brackets as names of their own', function () {
        $file = otherListCopy('un-sc-sample.xml', fn (string $xml): string => str_replace(
            '<FIRST_NAME>EXAMPLE TRADING NETWORK</FIRST_NAME>',
            '<FIRST_NAME>EXAMPLE FLEUVE ALLIANCE (EFA) ; GREAT EXAMPLE BUSINESS COMPANY (GEBC)</FIRST_NAME>',
            $xml,
        ));
        app(UnSanctionsListImporter::class)->importFile($file);

        $list = SepaSanctionsList::active(SepaSanctionsList::SOURCE_UN);
        assert($list instanceof SepaSanctionsList);
        $names = SepaSanctionsName::query()->where('list_id', $list->id)->where('entity_id', '7100001')->get();
        expect($names->where('strong', true)->pluck('normalised')->all())->toContain('EXAMPLE FLEUVE ALLIANCE', 'GREAT EXAMPLE BUSINESS COMPANY')
            ->and($names->where('strong', false)->pluck('normalised')->all())->toContain('EFA', 'GEBC')
            ->and($names->firstWhere('normalised', 'GEBC')?->whole_name)->toBe('GREAT EXAMPLE BUSINESS COMPANY (GEBC)');

        foreach (['Example Fleuve Alliance', 'Great Example Business Company', 'GEBC'] as $payee) {
            expect(otherListScreen('un', $payee)->outcome)->toBe(ScreeningResult::HIT);
        }
        expect(otherListScreen('un', 'GEBC Holdings')->outcome)->toBe(ScreeningResult::CLEAR);
    });

    it('keeps the same version when only the order of the entries changes', function () {
        expect(app(UnSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/un-sc-sample.xml')))->toBe('imported');

        $reordered = otherListCopy('un-sc-sample.xml', function (string $xml): string {
            preg_match_all('#<INDIVIDUAL>.*?</INDIVIDUAL>#s', $xml, $found);
            $people = $found[0];

            return str_replace(implode("\n    ", $people), implode("\n    ", array_reverse($people)), $xml);
        });
        expect(file_get_contents($reordered))->not->toBe(file_get_contents(base_path('tests/Fixtures/sepa/un-sc-sample.xml')))
            ->and(app(UnSanctionsListImporter::class)->importFile($reordered))->toBe('unchanged');
    });
});

describe('the list of the Financial Crime Investigation Service', function () {
    it('imports the companies with all their names and skips a removed one', function () {
        expect(app(LtSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/lt-fntt-sample.xml')))->toBe('imported');

        $list = SepaSanctionsList::active(SepaSanctionsList::SOURCE_LT);
        assert($list instanceof SepaSanctionsList);
        expect($list->entity_count)->toBe(2)
            ->and($list->generated_at?->toIso8601String())->toBe('2026-11-24T15:30:00+00:00');

        $names = SepaSanctionsName::query()->where('list_id', $list->id)->orderBy('id')->get();
        expect($names->pluck('entity_id')->unique()->values()->all())->toBe(['LTSL-900001', 'LTSL-900002'])
            ->and($names->every(fn (SepaSanctionsName $name): bool => $name->strong && $name->subject_type === 'enterprise'))->toBeTrue()
            ->and($names->pluck('normalised')->unique()->sort()->values()->all())->toBe(['PAVYZDZIU PREKYBA', 'SAMPLE LOGISTICS', 'SAMPLE LOGISTICS SIA', 'SIA SAMPLE LOGISTICS', 'TESTA FREIGHT', 'TESTA FREIGHT SIA'])
            ->and($names->firstWhere('entity_id', 'LTSL-900002')?->amended_on?->toDateString())->toBe('2026-12-01')
            ->and($names->firstWhere('entity_id', 'LTSL-900002')?->eu_reference)->toBe('LTSL-900002');
    });

    it('also keeps a company name without its legal form and without the words trading house', function () {
        $file = otherListCopy('lt-fntt-sample.xml', fn (string $xml): string => str_replace('Testa Freight SIA', 'UAB prekybos namai „Testa-Freight“', $xml));
        app(LtSanctionsListImporter::class)->importFile($file);

        foreach (['Sample Logistics', 'Testa-Freight', 'Testa Freight'] as $payee) {
            expect(otherListScreen('lt', $payee)->outcome)->toBe(ScreeningResult::HIT);
        }
        expect(otherListScreen('lt', 'Sample Shipping')->outcome)->toBe(ScreeningResult::CLEAR);
    });

    it('refuses a publication that is not official or not full', function (string $from, string $to, string $message) {
        $file = otherListCopy('lt-fntt-sample.xml', fn (string $xml): string => str_replace($from, $to, $xml));

        expect(fn () => app(LtSanctionsListImporter::class)->importFile($file))->toThrow(RuntimeException::class, $message);
    })->with([
        'a draft'  => ['<Status>OFFICIAL</Status>', '<Status>DRAFT</Status>', 'not an official'],
        'a change' => ['<DocumentType>FULL</DocumentType>', '<DocumentType>DELTA</DocumentType>', 'not the full list'],
        'no list'  => ['urn:lt:fntt:sanctions-list:1', 'urn:example:other', 'not the list of the Financial Crime Investigation Service'],
    ]);

    it('finds the file through the link on the list page of the service', function () {
        config(['sepa.screening.lt.url' => '', 'sepa.screening.lt.page_url' => 'https://fntt.lrv.lt/lt/tarptautines-finansines-sankcijos/sankcionuotu-asmenu-sarasas/']);
        Http::fake([
            'fntt.lrv.lt/lt/*'     => Http::response('<html><body><a href="/public/canonical/1/1446/fntt-sanctions-list_FULL.csv">CSV</a> <a href="/public/canonical/1/1447/fntt-sanctions-list_FULL.xml">XML</a></body></html>'),
            'fntt.lrv.lt/public/*' => Http::response((string) file_get_contents(base_path('tests/Fixtures/sepa/lt-fntt-sample.xml'))),
        ]);

        expect(app(LtSanctionsListImporter::class)->importFromUrl())->toBe('imported');
        Http::assertSent(fn ($request): bool => $request->url() === 'https://fntt.lrv.lt/public/canonical/1/1447/fntt-sanctions-list_FULL.xml');
    });

    it('does not follow a link to another website', function () {
        config(['sepa.screening.lt.url' => '', 'sepa.screening.lt.page_url' => 'https://fntt.lrv.lt/lt/list/']);
        Http::fake(['fntt.lrv.lt/*' => Http::response('<a href="https://elsewhere.example.invalid/fntt-sanctions-list_FULL.xml">XML</a>')]);

        expect(fn () => app(LtSanctionsListImporter::class)->importFromUrl())->toThrow(RuntimeException::class, 'no link');
    });
});

describe('the import command', function () {
    beforeEach(function () {
        config([
            'sepa.enabled'                   => true,
            'sepa.screening.provider'        => 'eu',
            'sepa.screening.lists'           => ['eu', 'un', 'lt'],
            'sepa.screening.eu.min_entities' => 1,
            'sepa.screening.eu.url'          => 'https://lists.example.test/eu.xml',
            'sepa.screening.un.url'          => 'https://lists.example.test/un.xml',
            'sepa.screening.lt.url'          => 'https://lists.example.test/lt.xml',
            'sepa.on_call.email'             => 'oncall@example.test',
        ]);
        Notification::fake();
    });

    /** @return list<string> */
    function importPages(): array
    {
        $texts = [];
        try {
            Notification::assertSentOnDemand(SepaOnCallPage::class, function (SepaOnCallPage $page) use (&$texts): bool {
                $texts[] = $page->text;

                return true;
            });
        } catch (PHPUnit\Framework\AssertionFailedError) {
            return [];
        }

        return $texts;
    }

    it('says that nothing was imported while screening against the lists is off', function () {
        config(['sepa.enabled' => false]);
        Http::fake();

        $this->artisan('sepa:sanctions-import', ['--list' => 'un'])
            ->expectsOutputToContain('No list was imported, because SEPA screening against the sanctions lists is off.')
            ->assertSuccessful();
        Http::assertNothingSent();
    });

    function fakeLists(int $unStatus = 200): void
    {
        Http::fake([
            'lists.example.test/eu.xml' => Http::response((string) file_get_contents(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'))),
            'lists.example.test/un.xml' => Http::response($unStatus === 200 ? (string) file_get_contents(base_path('tests/Fixtures/sepa/un-sc-sample.xml')) : '', $unStatus),
            'lists.example.test/lt.xml' => Http::response((string) file_get_contents(base_path('tests/Fixtures/sepa/lt-fntt-sample.xml'))),
        ]);
    }

    it('imports every configured list and checks the customers once', function () {
        fakeLists();

        $this->artisan('sepa:sanctions-import')
            ->expectsOutputToContain('The United Nations Security Council publishes it as its consolidated sanctions list.')
            ->assertSuccessful();

        expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU))->not->toBeNull()
            ->and(SepaSanctionsList::active(SepaSanctionsList::SOURCE_UN))->not->toBeNull()
            ->and(SepaSanctionsList::active(SepaSanctionsList::SOURCE_LT))->not->toBeNull()
            ->and(SepaScreeningRun::query()->where('trigger', 'list_import')->count())->toBe(1);

        $this->artisan('sepa:sanctions-import')->assertSuccessful();
        expect(SepaScreeningRun::query()->where('trigger', 'list_import')->count())->toBe(1);
    });

    it('imports the other lists when one fails, and pages the person on call about that one', function () {
        fakeLists(503);

        $this->artisan('sepa:sanctions-import')->assertFailed();
        $this->artisan('sepa:sanctions-import')->assertFailed();

        $pages = importPages();
        expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU))->not->toBeNull()
            ->and(SepaSanctionsList::active(SepaSanctionsList::SOURCE_LT))->not->toBeNull()
            ->and($pages)->toHaveCount(1)
            ->and($pages[0])->toContain('There is no United Nations sanctions list to screen against, so every SEPA payment stops.')
            ->and($pages[0])->toContain('Run the command sepa:sanctions-import --list=un on the server.');
    });

    it('pages once per list when a list fails while it can still be used', function () {
        // Fakes add up and the first match wins, so one fake answers both runs.
        Http::fake([
            'lists.example.test/eu.xml' => Http::response((string) file_get_contents(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'))),
            'lists.example.test/un.xml' => Http::sequence()->push((string) file_get_contents(base_path('tests/Fixtures/sepa/un-sc-sample.xml')))->push('', 503),
            'lists.example.test/lt.xml' => Http::response((string) file_get_contents(base_path('tests/Fixtures/sepa/lt-fntt-sample.xml'))),
        ]);
        $this->artisan('sepa:sanctions-import')->assertSuccessful();

        $this->artisan('sepa:sanctions-import')->assertFailed();

        $pages = importPages();
        expect($pages)->toHaveCount(1)
            ->and($pages[0])->toContain('The import of the United Nations sanctions list failed.');
    });

    it('imports a downloaded copy of one list', function () {
        $this->artisan('sepa:sanctions-import', ['--list' => 'un', '--file' => base_path('tests/Fixtures/sepa/un-sc-sample.xml')])->assertSuccessful();

        expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_UN))->not->toBeNull()
            ->and(SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU))->toBeNull();
    });

    it('refuses an unknown list', function () {
        $this->artisan('sepa:sanctions-import', ['--list' => 'xx'])->assertFailed();
    });
});
