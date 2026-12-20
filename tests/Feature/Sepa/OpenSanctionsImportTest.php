<?php

declare(strict_types=1);

use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaSanctionsName;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Domain\Sepa\Screening\OpenSanctionsImporter;
use App\Domain\Sepa\Screening\SanctionsListsScreening;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\SanctionsReportPack;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/*
 * OpenSanctions data (sanctions step 5f, owner decisions of 2026-12-20): the
 * entries of the European Union, United Nations and Lithuanian lists as
 * OpenSanctions publishes them, and the companies those entries own or
 * control, checked by our own matcher. The import is off by default and
 * needs the data delivery token of a licence.
 */

const OPEN_SANCTIONS_FIXTURE = 'tests/Fixtures/sepa/opensanctions-sample.ftm.json';
const OPEN_SANCTIONS_INDEX = 'https://delivery.example.test/datasets/latest/sanctions/index.json';

function openSanctionsFile(): string
{
    return (string) file_get_contents(base_path(OPEN_SANCTIONS_FIXTURE));
}

function openSanctionsCopy(callable $change): string
{
    $path = tempnam(sys_get_temp_dir(), 'oslist');
    file_put_contents($path, (string) $change(openSanctionsFile()));

    return (string) $path;
}

function openSanctionsIndex(string $checksum, string $fileUrl = 'https://delivery.example.test/artifacts/sanctions/20261220/entities.ftm.json'): string
{
    return (string) json_encode([
        'name'        => 'sanctions',
        'version'     => '20261220134704-tst',
        'last_export' => '2026-12-20T13:47:04',
        'resources'   => [
            ['name' => 'targets.simple.csv', 'url' => 'https://delivery.example.test/artifacts/sanctions/20261220/targets.simple.csv', 'checksum' => str_repeat('a', 40)],
            ['name' => 'entities.ftm.json', 'url' => $fileUrl, 'checksum' => $checksum],
        ],
    ]);
}

function openSanctionsFake(?string $checksum = null, string $location = 'https://cdn.example.test/sanctions/entities.ftm.json'): void
{
    Http::fake([
        'delivery.example.test/datasets/*'  => Http::response(openSanctionsIndex($checksum ?? sha1(openSanctionsFile()))),
        'delivery.example.test/artifacts/*' => Http::response('', 302, ['Location' => $location]),
        'cdn.example.test/*'                => Http::response(openSanctionsFile()),
    ]);
}

/**
 * @return list<SepaSanctionsName>
 */
function openSanctionsRows(string $entityId): array
{
    $list = SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS);

    return $list === null ? [] : array_values(SepaSanctionsName::query()->where('list_id', $list->id)->where('entity_id', $entityId)->orderBy('normalised')->get()->all());
}

function openSanctionsScreen(string $name): ScreeningResult
{
    config(['sepa.screening.lists' => ['os']]);

    return app(SanctionsListsScreening::class)->screen(new ScreeningSubject('outgoing', $name, 'DE89370400440532013000', 4000, null));
}

beforeEach(function (): void {
    config([
        'cache.default'                  => 'array',
        'sepa.enabled'                   => true,
        'sepa.screening.provider'        => 'eu',
        'sepa.screening.os.url'          => OPEN_SANCTIONS_INDEX,
        'sepa.screening.os.token'        => 'test-token',
        'sepa.screening.os.min_entities' => 1,
    ]);
});

describe('reading the OpenSanctions file', function (): void {
    it('imports the entries of the chosen lists with their names, birth dates and lists', function (): void {
        expect(app(OpenSanctionsImporter::class)->importFile(base_path(OPEN_SANCTIONS_FIXTURE)))->toBe('imported');

        $list = SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS);
        expect($list)->not->toBeNull()
            ->and($list?->entity_count)->toBe(8);

        $person = openSanctionsRows('NK-Tst1Person000000000001');
        expect(array_map(fn (SepaSanctionsName $row): string => $row->normalised . ($row->strong ? '' : ' (weak)'), $person))
            ->toBe(['IVAN PETROVICH TESTEROV', 'IVAN TESTEROV', 'VANYA TEST (weak)'])
            ->and($person[0]->subject_type)->toBe('person')
            ->and($person[0]->eu_reference)->toBe('EU, UN')
            ->and($person[0]->birth_dates)->toBe('1961-04-12,1962')
            ->and($person[0]->amended_on?->toDateString())->toBe('2025-01-01');

        expect(openSanctionsRows('NK-Tst2Person000000000002')[0]->eu_reference)->toBe('UN')
            ->and(openSanctionsRows('lt-fiu-tst-pavyzdys')[0]->eu_reference)->toBe('LT')
            ->and(openSanctionsRows('lt-fiu-tst-pavyzdys')[0]->subject_type)->toBe('enterprise');
    });

    it('leaves out entries of other countries\' lists, mentions without a sanction, vessels and addresses', function (): void {
        app(OpenSanctionsImporter::class)->importFile(base_path(OPEN_SANCTIONS_FIXTURE));

        foreach (['NK-TstUsOnly000000000001', 'NK-TstSecondary000000001', 'NK-TstVessel000000000001', 'addr-tst-1', 'eu-fsf-sanction-tst-1'] as $id) {
            expect(openSanctionsRows($id))->toBe([], $id);
        }
    });

    it('adds the companies that listed entries own or control, also through other companies', function (): void {
        app(OpenSanctionsImporter::class)->importFile(base_path(OPEN_SANCTIONS_FIXTURE));

        // 75 percent; two listed owners with 30 percent each; an unknown
        // share; 100 percent of a controlled company.
        foreach (['NK-TstCompanyOwned0000001', 'NK-TstCompanyAggregate001', 'NK-TstCompanyUnknownPct01', 'NK-TstCompanySecondLayer1'] as $id) {
            $rows = openSanctionsRows($id);
            expect($rows)->not->toBe([], $id)
                ->and($rows[0]->eu_reference)->toBe('owned or controlled')
                ->and($rows[0]->subject_type)->toBe('enterprise');
        }
        expect(array_map(fn (SepaSanctionsName $row): string => $row->normalised, openSanctionsRows('NK-TstCompanyOwned0000001')))
            ->toBe(['PRIMER HOLDING', 'PRIMER OLD HOLDING']);

        // 10 percent from a listed owner (the other 90 from an owner on no
        // chosen list), and companies that own each other with no listed owner.
        foreach (['NK-TstCompanyMinor0000001', 'NK-TstCycleA000000000001', 'NK-TstCycleB000000000001'] as $id) {
            expect(openSanctionsRows($id))->toBe([], $id);
        }
    });

    it('uses only the chosen datasets', function (): void {
        config(['sepa.screening.os.datasets' => ['lt_fiu_freezes']]);

        app(OpenSanctionsImporter::class)->importFile(base_path(OPEN_SANCTIONS_FIXTURE));

        expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS)?->entity_count)->toBe(1)
            ->and(openSanctionsRows('lt-fiu-tst-pavyzdys'))->not->toBe([])
            ->and(openSanctionsRows('NK-TstCompanyOwned0000001'))->toBe([]);
    });

    it('shortens an id longer than the column and keeps it apart from others', function (): void {
        app(OpenSanctionsImporter::class)->importFile(base_path(OPEN_SANCTIONS_FIXTURE));

        $long = 'eu-fsf-tst-very-long-identifier-of-a-listed-organisation-for-the-length-test';
        $short = substr($long, 0, 33) . '~' . substr(sha1($long), 0, 16);
        expect(strlen($short))->toBe(50)
            ->and(openSanctionsRows($short))->not->toBe([])
            ->and(openSanctionsRows($short)[0]->eu_reference)->toBe('EU');
    });

    it('keeps the version when a new export does not change the entries', function (): void {
        $importer = app(OpenSanctionsImporter::class);
        $importer->importFile(base_path(OPEN_SANCTIONS_FIXTURE));
        $first = SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS);

        // Another order and an entity of no chosen list.
        $other = openSanctionsCopy(function (string $file): string {
            $lines = array_reverse(array_filter(explode("\n", $file)));
            $lines[] = (string) json_encode(['id' => 'NK-TstNewOther0000000001', 'schema' => 'Person', 'properties' => ['name' => ['New Other Person'], 'topics' => ['sanction']], 'datasets' => ['ch_seco_sanctions']]);

            return implode("\n", $lines) . "\n";
        });

        expect($importer->importFile($other))->toBe('unchanged')
            ->and(SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS)?->id)->toBe($first?->id);
    });

    it('refuses a file in which a chosen dataset gives no entry', function (): void {
        config(['sepa.screening.os.datasets' => ['eu_fsf', 'un_sc_sanction']]);

        expect(fn () => app(OpenSanctionsImporter::class)->importFile(base_path(OPEN_SANCTIONS_FIXTURE)))
            ->toThrow(RuntimeException::class, 'gives no entry: un_sc_sanction');
        expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS))->toBeNull();
    });

    it('keeps the version when OpenSanctions only records a change of other data', function (): void {
        $importer = app(OpenSanctionsImporter::class);
        $importer->importFile(base_path(OPEN_SANCTIONS_FIXTURE));
        $first = SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS);

        $touched = openSanctionsCopy(fn (string $file): string => str_replace('"last_change":"2026-11-02T10:00:00"', '"last_change":"2026-12-19T09:00:00"', $file));

        expect($importer->importFile($touched))->toBe('unchanged')
            ->and(SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS)?->id)->toBe($first?->id)
            ->and(openSanctionsRows('NK-Tst1Person000000000001')[0]->amended_on?->toDateString())->toBe('2025-01-01');
    });

    it('reads a share given as a fraction or with a number of shares, and skips an ownership that ended', function (): void {
        $more = openSanctionsCopy(function (string $file): string {
            $lines = [];
            foreach ([['NK-TstSharesText00000001', '10% (1,000 shares)', null], ['NK-TstFraction0000000001', '0.75', null], ['NK-TstEnded0000000000001', '100', '2020-01-01']] as $i => [$id, $share, $ended]) {
                $lines[] = (string) json_encode(['id' => $id, 'schema' => 'Company', 'properties' => ['name' => ['Share Test Company ' . $i]], 'datasets' => ['gb_fcdo_sanctions']]);
                $ownership = ['owner' => ['NK-Tst1Person000000000001'], 'asset' => [$id], 'percentage' => [$share]];
                if ($ended !== null) {
                    $ownership['endDate'] = [$ended];
                }
                $lines[] = (string) json_encode(['id' => 'own-share-' . $i, 'schema' => 'Ownership', 'properties' => $ownership, 'datasets' => ['gb_fcdo_sanctions']]);
            }

            return $file . implode("\n", $lines) . "\n";
        });

        app(OpenSanctionsImporter::class)->importFile($more);

        expect(openSanctionsRows('NK-TstSharesText00000001'))->toBe([])
            ->and(openSanctionsRows('NK-TstFraction0000000001'))->not->toBe([])
            ->and(openSanctionsRows('NK-TstEnded0000000000001'))->toBe([]);
    });

    it('refuses a cut-off file or one with too few entries, and keeps the active list', function (): void {
        $importer = app(OpenSanctionsImporter::class);
        $importer->importFile(base_path(OPEN_SANCTIONS_FIXTURE));
        $active = SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS);

        $cut = openSanctionsCopy(fn (string $file): string => substr($file, 0, (int) (strlen($file) * 0.6)));
        expect(fn () => $importer->importFile($cut))->toThrow(RuntimeException::class, 'The OpenSanctions file is broken or incomplete, so it was not imported.');

        config(['sepa.screening.os.min_entities' => 100]);
        expect(fn () => $importer->importFile(base_path(OPEN_SANCTIONS_FIXTURE)))->toThrow(RuntimeException::class, 'too few entries');

        expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS)?->id)->toBe($active?->id);
    });
});

describe('screening against the OpenSanctions entries', function (): void {
    it('finds a listed person and a company that a listed person owns', function (): void {
        app(OpenSanctionsImporter::class)->importFile(base_path(OPEN_SANCTIONS_FIXTURE));

        $person = openSanctionsScreen('Ivan Testerov');
        $company = openSanctionsScreen('Primer Holding');

        expect($person->outcome)->toBe(ScreeningResult::HIT)
            ->and($person->entityKey)->toBe('os:NK-Tst1Person000000000001')
            ->and($company->outcome)->toBe(ScreeningResult::HIT)
            ->and($company->entityKey)->toBe('os:NK-TstCompanyOwned0000001')
            ->and(openSanctionsScreen('Minor Stake Trading')->outcome)->toBe(ScreeningResult::CLEAR);
    });

    it('describes an entry and a controlled company in the evidence pack', function (string $customerName, array $lines): void {
        app(OpenSanctionsImporter::class)->importFile(base_path(OPEN_SANCTIONS_FIXTURE));
        config(['sepa.screening.lists' => ['os']]);
        Notification::fake();
        $officer = User::factory()->create();
        $officer->assignRole('admin');
        $officer->assignRole('compliance_officer');
        app(CustomerScreening::class)->screen(User::factory()->create(['name' => $customerName]));
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        $pack = app(SanctionsReportPack::class)->build(SepaSanctionsReport::query()->sole(), $officer);

        foreach ($lines as $line) {
            expect($pack)->toContain($line);
        }
        expect($pack)->not->toContain('The entry\'s reference on the');
    })->with([
        'a listed person' => ['Ivan Testerov', [
            'OpenSanctions shows the entry on the European Union and United Nations sanctions lists.',
            'Its page at OpenSanctions is https://www.opensanctions.org/entities/NK-Tst1Person000000000001/.',
            'OpenSanctions first recorded the entry on 1 January 2025.',
        ]],
        'a controlled company' => ['Primer Holding', [
            'OpenSanctions shows that a person or company on the European Union, United Nations or Lithuanian sanctions lists owns or controls the entry.',
            'Its page at OpenSanctions is https://www.opensanctions.org/entities/NK-TstCompanyOwned0000001/.',
        ]],
    ]);
});

describe('downloading from the data delivery service', function (): void {
    beforeEach(function (): void {
        // The index of the fake says the export was made at 13:47 UTC that day.
        $this->travelTo(Illuminate\Support\Carbon::parse('2026-12-20 15:00:00', 'UTC'));
    });

    it('sends the delivery token to the delivery service only, never to the address it redirects to', function (): void {
        openSanctionsFake();

        expect(app(OpenSanctionsImporter::class)->importFromUrl())->toBe('imported')
            ->and(SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS)?->generated_at?->toDateTimeString())->toBe('2026-12-20 13:47:04');

        Http::assertSent(fn (Request $request): bool => $request->url() === OPEN_SANCTIONS_INDEX && $request->hasHeader('Authorization', 'Token test-token'));
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://delivery.example.test/artifacts/') && $request->hasHeader('Authorization', 'Token test-token'));
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://cdn.example.test/'));
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://cdn.example.test/') && $request->hasHeader('Authorization'));
    });

    it('only records the check when the export has not changed', function (): void {
        openSanctionsFake();
        $importer = app(OpenSanctionsImporter::class);
        $importer->importFromUrl();
        $this->travel(2)->hours();

        expect($importer->importFromUrl())->toBe('unchanged')
            ->and(SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS)?->checked_at?->gt(now()->subMinute()))->toBeTrue();
        expect(collect(Http::recorded())->filter(fn (array $pair): bool => str_starts_with($pair[0]->url(), 'https://cdn.example.test/'))->count())->toBe(1);
    });

    it('reads the file again when the chosen datasets change, even if the export did not', function (): void {
        openSanctionsFake();
        $importer = app(OpenSanctionsImporter::class);
        $importer->importFromUrl();

        config(['sepa.screening.os.datasets' => ['eu_fsf', 'un_sc_sanctions', 'lt_fiu_freezes']]);
        $importer->importFromUrl();

        expect(collect(Http::recorded())->filter(fn (array $pair): bool => str_starts_with($pair[0]->url(), 'https://cdn.example.test/'))->count())->toBe(2);
    });

    it('refuses an export older than the list may be, without recording a check', function (): void {
        openSanctionsFake();
        app(OpenSanctionsImporter::class)->importFromUrl();
        $checked = SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS)?->checked_at;
        $this->travel(30)->hours();

        expect(fn () => app(OpenSanctionsImporter::class)->importFromUrl())->toThrow(RuntimeException::class, 'OpenSanctions has not published a new export');
        expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS)?->checked_at?->toDateTimeString())->toBe($checked?->toDateTimeString());
    });

    it('does not send the token for a file on another host', function (): void {
        Http::fake([
            'delivery.example.test/datasets/*' => Http::response(openSanctionsIndex(sha1(openSanctionsFile()), 'https://files.example.test/sanctions/entities.ftm.json')),
            'files.example.test/*'             => Http::response(openSanctionsFile()),
        ]);

        expect(app(OpenSanctionsImporter::class)->importFromUrl())->toBe('imported');
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://files.example.test/') && $request->hasHeader('Authorization'));
    });

    it('refuses a file whose checksum differs from the index', function (): void {
        openSanctionsFake(str_repeat('0', 40));

        expect(fn () => app(OpenSanctionsImporter::class)->importFromUrl())->toThrow(RuntimeException::class, 'does not match the checksum');
        expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS))->toBeNull();
    });

    it('refuses to start without the delivery token', function (): void {
        config(['sepa.screening.os.token' => '']);
        Http::fake();

        expect(fn () => app(OpenSanctionsImporter::class)->importFromUrl())->toThrow(RuntimeException::class, 'SEPA_OPENSANCTIONS_TOKEN');
        Http::assertNothingSent();
    });

    it('refuses a redirect to an address without https', function (): void {
        openSanctionsFake(null, 'http://cdn.example.test/sanctions/entities.ftm.json');

        expect(fn () => app(OpenSanctionsImporter::class)->importFromUrl())->toThrow(RuntimeException::class, 'https');
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), 'http://cdn.example.test/'));
    });

    it('does not page the person on call when a list that screening does not use yet fails', function (): void {
        config(['sepa.screening.lists' => ['eu'], 'sepa.on_call.email' => 'oncall@example.test']);
        Notification::fake();
        Http::fake(['delivery.example.test/*' => Http::response('', 503)]);

        $this->artisan('sepa:sanctions-import', ['--list' => 'os'])->assertFailed();

        Notification::assertNothingSent();
    });

    it('keeps the import command out of Telescope, which would read the whole download into memory', function (): void {
        expect(config('telescope.ignore_commands'))->toContain('sepa:sanctions-import');
    });

    it('imports the OpenSanctions data with the import command, and a downloaded copy of it', function (): void {
        openSanctionsFake();

        $this->artisan('sepa:sanctions-import', ['--list' => 'os'])
            ->expectsOutputToContain('OpenSanctions publishes it from the European Union, United Nations and Lithuanian lists')
            ->assertSuccessful();
        expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS))->not->toBeNull();

        SepaSanctionsList::query()->delete();
        $this->artisan('sepa:sanctions-import', ['--list' => 'os', '--file' => base_path(OPEN_SANCTIONS_FIXTURE)])->assertSuccessful();
        expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS))->not->toBeNull();
    });
});
