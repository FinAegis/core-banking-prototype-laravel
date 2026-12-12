<?php

declare(strict_types=1);

use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaSanctionsName;
use App\Domain\Sepa\Screening\EuSanctionsListImporter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
 * The EU consolidated sanctions list is imported as a new list that becomes
 * active only after the whole file was read and it holds enough subjects.
 * A broken download never replaces the active list.
 */

function euFixture(): string
{
    return base_path('tests/Fixtures/sepa/eu-fsf-sample.xml');
}

/** A copy of the fixture with another globalFileId (or other changes). */
function euFixtureCopy(string $globalFileId, ?callable $change = null): string
{
    $xml = (string) file_get_contents(euFixture());
    $xml = str_replace('globalFileId="900001"', 'globalFileId="' . $globalFileId . '"', $xml);
    if ($change !== null) {
        $xml = (string) $change($xml);
    }
    $path = tempnam(sys_get_temp_dir(), 'eufsf');
    file_put_contents($path, $xml);

    return $path;
}

beforeEach(function () {
    // CI runs on Redis: keys from earlier tests would leak in.
    config(['cache.default' => 'array', 'sepa.screening.eu.min_entities' => 1]);
});

it('imports the file as the active list with normalised names', function () {
    expect(app(EuSanctionsListImporter::class)->importFile(euFixture()))->toBe('imported');

    $list = SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU);
    assert($list instanceof SepaSanctionsList);

    expect($list->global_file_id)->toBe('900001')
        ->and($list->entity_count)->toBe(3)
        ->and($list->name_count)->toBe(5)
        ->and($list->checked_at)->not->toBeNull()
        ->and($list->generated_at?->toDateString())->toBe('2026-12-10');

    $ivan = SepaSanctionsName::query()->where('list_id', $list->id)->where('whole_name', 'Ivan Testovich Petrenko')->first();
    assert($ivan instanceof SepaSanctionsName);
    expect($ivan->normalised)->toBe('IVAN TESTOVICH PETRENKO')
        ->and($ivan->strong)->toBeTrue()
        ->and($ivan->eu_reference)->toBe('EU.9001.01')
        ->and($ivan->subject_type)->toBe('person');

    $weak = SepaSanctionsName::query()->where('whole_name', 'Vanya')->first();
    assert($weak instanceof SepaSanctionsName);
    expect($weak->strong)->toBeFalse();

    $cyrillic = SepaSanctionsName::query()->where('whole_name', 'Иван Петренко')->first();
    assert($cyrillic instanceof SepaSanctionsName);
    expect($cyrillic->normalised)->toBe('IVAN PETRENKO');

    $company = SepaSanctionsName::query()->where('entity_id', '9002')->first();
    assert($company instanceof SepaSanctionsName);
    expect($company->normalised)->toBe('EXAMPLEWORKS TRADING')
        ->and($company->subject_type)->toBe('enterprise');
});

it('stores the birth dates of a person on every one of their names', function () {
    app(EuSanctionsListImporter::class)->importFile(euFixture());

    $dates = SepaSanctionsName::query()->where('entity_id', '9001')->pluck('birth_dates')->unique()->values()->all();
    expect($dates)->toBe(['1970-05-14,1971']);

    expect(SepaSanctionsName::query()->where('entity_id', '9003')->value('birth_dates'))->toBe('~1980,1985-03,1990..1992')
        ->and(SepaSanctionsName::query()->where('entity_id', '9002')->value('birth_dates'))->toBeNull();
});

it('changes nothing but the check time when the same file comes again', function () {
    $importer = app(EuSanctionsListImporter::class);
    $importer->importFile(euFixture());
    $first = SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU);
    assert($first instanceof SepaSanctionsList);
    $checked = $first->checked_at;
    assert($checked !== null);

    $this->travel(5)->hours();

    expect($importer->importFile(euFixture()))->toBe('unchanged')
        ->and(SepaSanctionsList::query()->count())->toBe(1)
        ->and(SepaSanctionsName::query()->count())->toBe(5)
        ->and($first->fresh()?->checked_at?->greaterThan($checked))->toBeTrue();
});

it('makes a new file active, keeps the previous one and deletes older ones', function () {
    $importer = app(EuSanctionsListImporter::class);
    $importer->importFile(euFixture());
    $importer->importFile(euFixtureCopy('900002'));

    expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU)?->global_file_id)->toBe('900002')
        ->and(SepaSanctionsList::query()->where('status', SepaSanctionsList::SUPERSEDED)->pluck('global_file_id')->all())
        ->toBe(['900001']);

    $importer->importFile(euFixtureCopy('900003'));

    expect(SepaSanctionsList::query()->orderBy('id')->pluck('global_file_id')->all())->toBe(['900002', '900003'])
        ->and(SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU)?->global_file_id)->toBe('900003')
        ->and(SepaSanctionsName::query()->count())->toBe(10);
});

it('keeps the active list when the file is cut off halfway', function () {
    $importer = app(EuSanctionsListImporter::class);
    $importer->importFile(euFixture());

    $truncated = euFixtureCopy('900002', fn (string $xml): string => substr($xml, 0, (int) (strlen($xml) * 0.7)));

    expect(fn () => $importer->importFile($truncated))->toThrow(RuntimeException::class);

    expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU)?->global_file_id)->toBe('900001')
        ->and(SepaSanctionsList::query()->where('status', SepaSanctionsList::IMPORTING)->count())->toBe(0)
        ->and(SepaSanctionsList::query()->count())->toBe(1)
        ->and(SepaSanctionsName::query()->count())->toBe(5);
});

it('refuses a file with too few subjects', function () {
    $importer = app(EuSanctionsListImporter::class);
    $importer->importFile(euFixture());
    config(['sepa.screening.eu.min_entities' => 1000]);

    expect(fn () => $importer->importFile(euFixtureCopy('900002')))->toThrow(RuntimeException::class, 'too few');

    expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU)?->global_file_id)->toBe('900001')
        ->and(SepaSanctionsList::query()->count())->toBe(1);
});

it('refuses a file that is not the EU export', function () {
    $other = euFixtureCopy('900002', fn (string $xml): string => str_replace(
        'http://eu.europa.ec/fpi/fsd/export',
        'http://example.invalid/other',
        $xml,
    ));

    expect(fn () => app(EuSanctionsListImporter::class)->importFile($other))->toThrow(RuntimeException::class);
    expect(SepaSanctionsList::query()->count())->toBe(0);
});

it('downloads the file from the configured address', function () {
    config(['sepa.screening.eu.url' => 'https://lists.example.invalid/eu.xml']);
    Http::fake(['lists.example.invalid/*' => Http::response((string) file_get_contents(euFixture()), 200)]);

    expect(app(EuSanctionsListImporter::class)->importFromUrl())->toBe('imported')
        ->and(SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU)?->entity_count)->toBe(3);
});

it('changes nothing when the download fails', function () {
    config(['sepa.screening.eu.url' => 'https://lists.example.invalid/eu.xml']);
    Http::fake(['lists.example.invalid/*' => Http::response('down', 500)]);

    expect(fn () => app(EuSanctionsListImporter::class)->importFromUrl())->toThrow(RuntimeException::class);
    expect(SepaSanctionsList::query()->count())->toBe(0);
});

it('imports from a file on the command line and names the source', function () {
    $this->artisan('sepa:sanctions-import', ['--file' => euFixture()])
        ->expectsOutputToContain('European Commission')
        ->assertSuccessful();

    expect(SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU))->not->toBeNull();
});

it('does nothing on the schedule while SEPA is off or another provider is used', function () {
    Http::fake();
    config(['sepa.enabled' => false, 'sepa.screening.provider' => 'eu']);
    $this->artisan('sepa:sanctions-import')->assertSuccessful();

    config(['sepa.enabled' => true, 'sepa.screening.provider' => 'simulated']);
    $this->artisan('sepa:sanctions-import')->assertSuccessful();

    Http::assertNothingSent();
    expect(SepaSanctionsList::query()->count())->toBe(0);
});

it('stops when another import holds the lock', function () {
    $lock = Cache::lock('sepa:sanctions-import', 60);
    expect($lock->get())->toBeTrue();

    $this->artisan('sepa:sanctions-import', ['--file' => euFixture()])->assertFailed();
    expect(SepaSanctionsList::query()->count())->toBe(0);

    $lock->release();
});

it('uses the public EU link when the address setting is empty', function () {
    config(['sepa.screening.eu.url' => '']);
    Http::fake(['webgate.ec.europa.eu/*' => Http::response((string) file_get_contents(euFixture()), 200)]);

    expect(app(EuSanctionsListImporter::class)->importFromUrl())->toBe('imported');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'xmlFullSanctionsList_1_1'));
});

it('reads every subject of a file without spaces between the tags', function () {
    $compact = euFixtureCopy('900002', fn (string $xml): string => (string) preg_replace('/>\s+</', '><', $xml));

    expect(app(EuSanctionsListImporter::class)->importFile($compact))->toBe('imported');

    $list = SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU);
    expect($list?->entity_count)->toBe(3)
        ->and($list?->name_count)->toBe(5);
});

it('logs a failed import for the operator', function () {
    $log = Log::spy();
    config(['sepa.screening.eu.min_entities' => 1000]);

    $this->artisan('sepa:sanctions-import', ['--file' => euFixture()])->assertFailed();

    $log->shouldHaveReceived('critical')->once()->withArgs(fn (string $message): bool => str_contains($message, 'sanctions list'));
});
