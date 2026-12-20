<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Models\SepaSanctionsList;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use JsonException;
use RuntimeException;
use SplFileObject;
use Throwable;

/**
 * Imports the OpenSanctions data on the European Union, United Nations and
 * Lithuanian lists (sanctions step 5f, owner decisions of 2026-12-20). An
 * entry is every person or company that OpenSanctions shows on one of the
 * chosen datasets, and every company that such an entry owns or controls
 * according to the ownership records in the same export, directly or through
 * other companies (legal review of 2026-12-18, point M5: the freeze covers
 * funds that a listed person owns or controls).
 *
 * The data is licensed. The index and the file are read from the data
 * delivery service with the delivery token, and the token never goes to
 * another host (SanctionsListStore::send()).
 */
final class OpenSanctionsImporter
{
    /** The index of the sanctions collection on the data delivery service. */
    public const string DEFAULT_URL = 'https://delivery.opensanctions.com/datasets/latest/sanctions/index.json';

    /**
     * The checksum of the export last imported, the inputs it was read with
     * and the version it gave.
     */
    public const string CHECKSUM_KEY = 'sepa:opensanctions:checksum';

    /** Raise it when the reading of the file changes, so the next import reads it again. */
    private const string READER_VERSION = '1';

    /** The reason kept for a company that is on no list itself. */
    public const string CONTROLLED = 'owned or controlled';

    private const string WHAT = 'OpenSanctions data';

    /** The export read: one entity in the FollowTheMoney format per line. */
    private const string RESOURCE = 'entities.ftm.json';

    /** The kinds of entity a party to a payment can be. */
    private const array SCHEMAS = ['Person', 'LegalEntity', 'Organization', 'Company', 'PublicBody'];

    /** The names of the lists, in the order they are named. */
    private const array LIST_WORDS = [
        'EU' => 'European Union',
        'UN' => 'United Nations',
        'LT' => 'Lithuanian',
    ];

    private const int ID_LENGTH = 50;

    public function __construct(private readonly SanctionsListStore $store)
    {
    }

    /**
     * @return string "imported" or "unchanged"
     */
    public function importFromUrl(): string
    {
        $token = trim((string) config('sepa.screening.os.token', ''));
        if ($token === '') {
            throw new RuntimeException('The OpenSanctions data is licensed and is downloaded only with the data delivery token. Set SEPA_OPENSANCTIONS_TOKEN on the server.');
        }
        $indexUrl = trim((string) config('sepa.screening.os.url', ''));
        $indexUrl = $indexUrl !== '' ? $indexUrl : self::DEFAULT_URL;
        $header = ['Authorization' => 'Token ' . $token];

        [$fileUrl, $checksum, $generatedAt] = $this->index($this->store->fetch($indexUrl, 'index of the ' . self::WHAT, 60, 5242880, $header));

        // An export as old as the list may be is no check of the lists.
        $maxAge = SanctionsListSources::maxAgeHours('os');
        if ($generatedAt !== null && $generatedAt->lt(now()->subHours($maxAge))) {
            throw new RuntimeException('OpenSanctions has not published a new export since ' . $generatedAt->toDateTimeString() . " UTC, more than {$maxAge} hours ago, so the data was not marked as checked.");
        }

        // The same export, read the same way as last time: the data was
        // checked and nothing changed.
        $inputs = $this->inputs();
        $active = SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS);
        if ($active !== null && Cache::get(self::CHECKSUM_KEY) === $checksum . '|' . $inputs . '|' . $active->global_file_id) {
            $active->forceFill(['checked_at' => now()])->save();

            return 'unchanged';
        }

        $outcome = $this->store->download(
            $fileUrl,
            self::WHAT,
            (int) config('sepa.screening.os.timeout_seconds', 600),
            (int) config('sepa.screening.os.max_bytes', 1073741824),
            function (string $path) use ($checksum, $generatedAt): string {
                if (! hash_equals($checksum, (string) sha1_file($path))) {
                    throw new RuntimeException('The downloaded OpenSanctions file does not match the checksum in its index, so it was not imported.');
                }

                return $this->importFile($path, $generatedAt);
            },
            self::sameHost($fileUrl, $indexUrl) ? $header : [],
        );

        $imported = SepaSanctionsList::active(SepaSanctionsList::SOURCE_OS);
        if ($imported !== null) {
            Cache::forever(self::CHECKSUM_KEY, $checksum . '|' . $inputs . '|' . $imported->global_file_id);
        }

        return $outcome;
    }

    /**
     * @return string "imported" or "unchanged"
     */
    public function importFile(string $path, ?Carbon $generatedAt = null): string
    {
        $chosen = $this->datasets();
        [$listed, $owners, $perDataset] = $this->listedAndOwners($path, $chosen);
        // A dataset that gives nothing is a wrong name, a renamed dataset or
        // an export without it; its entries and the companies they own would
        // be gone without anyone noticing.
        $empty = array_values(array_filter($chosen, static fn (string $dataset): bool => ($perDataset[$dataset] ?? 0) === 0));
        if ($empty !== []) {
            throw new RuntimeException('A chosen dataset gives no entry: ' . implode(', ', $empty) . '. Check SEPA_OPENSANCTIONS_DATASETS against the datasets OpenSanctions publishes. The OpenSanctions file was not imported.');
        }
        $controlled = self::controlled($listed, $owners);
        [$entities, $listedFound, $rows] = $this->names($path, $listed, $controlled);

        $minimum = max(1, (int) config('sepa.screening.os.min_entities', 2000));
        if ($listedFound < $minimum) {
            throw new RuntimeException("The OpenSanctions file holds too few entries ({$listedFound}, at least {$minimum} expected), so it was not imported.");
        }

        return $this->store->store(
            SepaSanctionsList::SOURCE_OS,
            ['global_file_id' => SanctionsListStore::contentId('os-', $rows), 'generated_at' => $generatedAt],
            $entities,
            $rows,
        );
    }

    /**
     * What the evidence pack says about an entry: why it is there, and its
     * page at OpenSanctions (not for an id that had to be shortened).
     *
     * @return list<string>
     */
    public static function describe(string $entityId, ?string $reason): array
    {
        if ($reason === self::CONTROLLED) {
            $codes = array_values(array_unique(array_map(self::code(...), (array) config('sepa.screening.os.datasets', []))));
            $lines = ['OpenSanctions shows that a person or company on the ' . self::words($codes, 'or') . ' sanctions lists owns or controls the entry.'];
        } else {
            $codes = array_values(array_filter(array_map('trim', explode(',', (string) $reason)), static fn (string $code): bool => $code !== ''));
            $lines = ['OpenSanctions shows the entry on the ' . self::words($codes, 'and') . ' sanctions ' . (count($codes) > 1 ? 'lists' : 'list') . '.'];
        }
        if (! str_contains($entityId, '~')) {
            $lines[] = 'Its page at OpenSanctions is https://www.opensanctions.org/entities/' . $entityId . '/.';
        }

        return $lines;
    }

    /**
     * The id kept for an entity: OpenSanctions ids can be longer than the
     * column, so a long one keeps its start and a part of its hash.
     */
    public static function shortId(string $id): string
    {
        return strlen($id) <= self::ID_LENGTH ? $id : substr($id, 0, 33) . '~' . substr(sha1($id), 0, 16);
    }

    /**
     * The file's address, its SHA-1 checksum and the time of the export.
     *
     * @return array{0: string, 1: string, 2: ?Carbon}
     */
    private function index(string $body): array
    {
        try {
            $index = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('The index of the ' . self::WHAT . ' could not be read.', 0, $e);
        }
        if (! is_array($index)) {
            throw new RuntimeException('The index of the ' . self::WHAT . ' could not be read.');
        }

        foreach ((array) ($index['resources'] ?? []) as $resource) {
            if (! is_array($resource) || ($resource['name'] ?? null) !== self::RESOURCE) {
                continue;
            }
            $url = (string) ($resource['url'] ?? '');
            $checksum = strtolower((string) ($resource['checksum'] ?? ''));
            if ($url === '' || preg_match('/^[0-9a-f]{40}$/', $checksum) !== 1) {
                break;
            }
            $exported = (string) ($index['last_export'] ?? '');
            try {
                $generatedAt = $exported !== '' ? Carbon::parse($exported, 'UTC') : null;
            } catch (Throwable) {
                $generatedAt = null;
            }

            return [$url, $checksum, $generatedAt];
        }

        throw new RuntimeException('The index of the ' . self::WHAT . ' does not name the file ' . self::RESOURCE . ' with its checksum.');
    }

    /**
     * The first reading: the entries on the chosen datasets with the lists
     * they are on, and every ownership record. An entry is the entity of a
     * sanction record from a chosen dataset, or an entity with the topic
     * "sanction" that a chosen dataset names.
     *
     * @param list<string> $chosen
     *
     * @return array{0: array<string, array<string, true>>, 1: array<string, array<string, ?float>>, 2: array<string, int>} the lists by entity id; the owners' shares by owned entity id; listings by dataset
     */
    private function listedAndOwners(string $path, array $chosen): array
    {
        $listed = [];
        $owners = [];
        $perDataset = [];
        foreach ($this->entities($path) as $entity) {
            $properties = $entity['properties'];
            $ours = array_values(array_intersect($entity['datasets'], $chosen));
            if ($entity['schema'] === 'Sanction') {
                foreach (self::values($properties, 'entity') as $target) {
                    foreach ($ours as $dataset) {
                        $listed[$target][self::code($dataset)] = true;
                        $perDataset[$dataset] = ($perDataset[$dataset] ?? 0) + 1;
                    }
                }

                continue;
            }
            if ($entity['schema'] === 'Ownership') {
                if (self::ended(self::values($properties, 'endDate'))) {
                    continue;
                }
                $share = self::share(self::values($properties, 'percentage'));
                foreach (self::values($properties, 'asset') as $asset) {
                    foreach (self::values($properties, 'owner') as $owner) {
                        // Records from several sources about the same holding
                        // are one holding: a known share wins over none.
                        $known = $owners[$asset][$owner] ?? null;
                        $owners[$asset][$owner] = $known === null ? $share : ($share === null ? $known : max($known, $share));
                    }
                }

                continue;
            }
            if ($ours !== [] && in_array('sanction', self::values($properties, 'topics'), true)) {
                foreach ($ours as $dataset) {
                    $listed[$entity['id']][self::code($dataset)] = true;
                    $perDataset[$dataset] = ($perDataset[$dataset] ?? 0) + 1;
                }
            }
        }

        return [$listed, $owners, $perDataset];
    }

    /**
     * The entities that entries own or control: the owners on a list or
     * already controlled hold more than 50 percent together, or one of them
     * holds a share that is not known. Repeated until nothing changes, so a
     * company owned through other companies counts too.
     *
     * @param array<string, array<string, true>> $listed
     * @param array<string, array<string, ?float>> $owners
     *
     * @return array<string, true>
     */
    private static function controlled(array $listed, array $owners): array
    {
        $controlled = [];
        do {
            $added = false;
            foreach ($owners as $asset => $holders) {
                $asset = (string) $asset;
                if (isset($listed[$asset]) || isset($controlled[$asset])) {
                    continue;
                }
                $total = 0.0;
                $unknown = false;
                foreach ($holders as $owner => $share) {
                    $owner = (string) $owner;
                    if (! isset($listed[$owner]) && ! isset($controlled[$owner])) {
                        continue;
                    }
                    if ($share === null) {
                        $unknown = true;

                        break;
                    }
                    $total += $share;
                }
                if ($unknown || $total > 50.0) {
                    $controlled[$asset] = true;
                    $added = true;
                }
            }
        } while ($added);

        return $controlled;
    }

    /**
     * The second reading: the names of the entries and the companies they
     * control. "name", "alias" and "previousName" are strong names;
     * "weakAlias" is weak and hits only when the words are the same.
     *
     * @param array<string, array<string, true>> $listed
     * @param array<string, true> $controlled
     *
     * @return array{0: int, 1: int, 2: list<array{entity_id: string, eu_reference: ?string, subject_type: string, whole_name: string, normalised: string, strong: bool, birth_dates: ?string, amended_on: ?string}>} entities with names, listed entities with names, rows
     */
    private function names(string $path, array $listed, array $controlled): array
    {
        $entities = 0;
        $listedFound = 0;
        $rows = [];
        foreach ($this->entities($path) as $entity) {
            $id = $entity['id'];
            if (! in_array($entity['schema'], self::SCHEMAS, true) || (! isset($listed[$id]) && ! isset($controlled[$id]))) {
                continue;
            }
            $properties = $entity['properties'];
            $person = $entity['schema'] === 'Person';
            $reason = isset($listed[$id]) ? self::reason(array_keys($listed[$id])) : self::CONTROLLED;
            $birthDates = $person ? self::birthDates(self::values($properties, 'birthDate')) : null;
            // The date OpenSanctions first recorded the entry. Its last
            // change moves whenever any source of the merged entity changes
            // anything, which would make a new version and suspend the
            // clearances of the entry every few days; a change of the names,
            // birth dates or lists still changes the entry's fingerprint.
            $recorded = $entity['first_seen'] !== '' ? $entity['first_seen'] : $entity['last_change'];
            $amendedOn = preg_match('/^\d{4}-\d{2}-\d{2}/', $recorded) === 1 ? substr($recorded, 0, 10) : null;

            $own = [];
            foreach (['name' => true, 'alias' => true, 'previousName' => true, 'weakAlias' => false] as $property => $strong) {
                foreach (self::values($properties, $property) as $name) {
                    $normalised = SanctionsNameNormaliser::normalise($name);
                    if ($normalised === '') {
                        continue;
                    }
                    if (isset($own[$normalised])) {
                        $own[$normalised]['strong'] = $own[$normalised]['strong'] || $strong;

                        continue;
                    }
                    $own[$normalised] = [
                        'entity_id'    => self::shortId($id),
                        'eu_reference' => mb_substr($reason, 0, 50),
                        'subject_type' => $person ? 'person' : 'enterprise',
                        'whole_name'   => mb_substr($name, 0, 500),
                        'normalised'   => mb_substr($normalised, 0, 500),
                        'strong'       => $strong,
                        'birth_dates'  => $birthDates,
                        'amended_on'   => $amendedOn,
                    ];
                }
            }
            if ($own === []) {
                continue;
            }
            $entities++;
            if (isset($listed[$id])) {
                $listedFound++;
            }
            array_push($rows, ...array_values($own));
        }

        return [$entities, $listedFound, $rows];
    }

    /**
     * The entities of the file, one per line. A line that is not an entity
     * means the file is cut off or broken.
     *
     * @return iterable<array{id: string, schema: string, properties: array<string, mixed>, datasets: list<string>, first_seen: string, last_change: string}>
     */
    private function entities(string $path): iterable
    {
        $broken = 'The OpenSanctions file is broken or incomplete, so it was not imported.';
        if (! is_readable($path) || filesize($path) === 0) {
            throw new RuntimeException($broken);
        }
        $file = new SplFileObject($path, 'rb');
        $file->fseek(-1, SEEK_END);
        if ($file->fread(1) !== "\n") {
            throw new RuntimeException($broken);
        }
        $file->rewind();

        while (! $file->eof()) {
            $line = trim((string) $file->fgets());
            if ($line === '') {
                continue;
            }
            try {
                $entity = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new RuntimeException($broken, 0, $e);
            }
            if (! is_array($entity) || ! is_string($entity['id'] ?? null) || $entity['id'] === '' || ! is_string($entity['schema'] ?? null)) {
                throw new RuntimeException($broken);
            }

            yield [
                'id'          => $entity['id'],
                'schema'      => $entity['schema'],
                'properties'  => is_array($entity['properties'] ?? null) ? $entity['properties'] : [],
                'datasets'    => array_values(array_filter((array) ($entity['datasets'] ?? []), 'is_string')),
                'first_seen'  => is_string($entity['first_seen'] ?? null) ? $entity['first_seen'] : '',
                'last_change' => is_string($entity['last_change'] ?? null) ? $entity['last_change'] : '',
            ];
        }
    }

    /** What the reading depends on besides the file: the datasets and the reader. */
    private function inputs(): string
    {
        return substr(sha1(self::READER_VERSION . '|' . implode(',', $this->datasets())), 0, 12);
    }

    /**
     * @return list<string>
     */
    private function datasets(): array
    {
        return array_values(array_unique(array_map(
            static fn ($name): string => strtolower(trim((string) $name)),
            (array) config('sepa.screening.os.datasets', []),
        )));
    }

    /**
     * @param array<string, mixed> $properties
     *
     * @return list<string>
     */
    private static function values(array $properties, string $name): array
    {
        $values = [];
        foreach ((array) ($properties[$name] ?? []) as $value) {
            if (is_string($value) && trim($value) !== '') {
                $values[] = trim($value);
            }
        }

        return $values;
    }

    /**
     * The share of an ownership record in percent, or null when it cannot be
     * read. A number with a percent sign wins ("10% (1,000 shares)" is 10);
     * otherwise numbers above 100 are not a share, and a fraction such as
     * 0.75 is 75 percent. Several values or a range ("50-75") give the
     * largest.
     *
     * @param list<string> $values
     */
    private static function share(array $values): ?float
    {
        $number = '\\d{1,3}(?:,\\d{3})+(?:\\.\\d+)?|\\d+(?:[.,]\\d+)?';
        $share = null;
        foreach ($values as $value) {
            if (preg_match_all('/(' . $number . ')\\s*%/', $value, $percent) > 0) {
                $found = array_map(self::number(...), $percent[1]);
            } else {
                preg_match_all('/' . $number . '/', $value, $plain);
                $found = array_map(static fn (string $text): float => ($n = self::number($text)) < 1.0 && preg_match('/[.,]/', $text) === 1 ? $n * 100 : $n, $plain[0]);
            }
            foreach ($found as $candidate) {
                if ($candidate <= 100.0) {
                    $share = $share === null ? $candidate : max($share, $candidate);
                }
            }
        }

        return $share;
    }

    private static function number(string $text): float
    {
        return (float) (preg_match('/,\\d{3}/', $text) === 1 ? str_replace(',', '', $text) : str_replace(',', '.', $text));
    }

    /**
     * Whether the ownership ended before today.
     *
     * @param list<string> $values
     */
    private static function ended(array $values): bool
    {
        $today = now()->toDateString();
        foreach ($values as $value) {
            if (preg_match('/^\\d{4}-\\d{2}-\\d{2}/', $value) === 1 ? substr($value, 0, 10) < $today : (preg_match('/^\\d{4}$/', $value) === 1 && (int) $value < (int) substr($today, 0, 4))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The birth dates as SanctionsBirthDates tokens: a full date, a month or
     * a year as given; anything else becomes "?", which rules nobody out.
     *
     * @param list<string> $values
     */
    private static function birthDates(array $values): ?string
    {
        $tokens = [];
        foreach ($values as $value) {
            $tokens[preg_match('/^\d{4}(-\d{2}(-\d{2})?)?$/', $value) === 1 ? $value : '?'] = true;
        }

        return $tokens === [] ? null : mb_substr(implode(',', array_keys($tokens)), 0, 1000);
    }

    /** The short name of a dataset's list: "eu_fsf" is EU. */
    private static function code(string $dataset): string
    {
        return strtoupper(explode('_', trim($dataset))[0]);
    }

    /**
     * The lists an entry is on, as "EU, UN": the European Union, United
     * Nations and Lithuanian lists first, then any other in name order.
     *
     * @param list<string> $codes
     */
    private static function reason(array $codes): string
    {
        $order = array_keys(self::LIST_WORDS);
        usort($codes, static function (string $a, string $b) use ($order): int {
            $ia = array_search($a, $order, true);
            $ib = array_search($b, $order, true);

            return [$ia === false ? PHP_INT_MAX : $ia, $a] <=> [$ib === false ? PHP_INT_MAX : $ib, $b];
        });

        return implode(', ', $codes);
    }

    /**
     * The lists in words, as "European Union, United Nations or Lithuanian".
     *
     * @param list<string> $codes
     */
    private static function words(array $codes, string $last): string
    {
        $words = array_map(static fn (string $code): string => self::LIST_WORDS[$code] ?? $code, explode(', ', self::reason($codes)));
        if (count($words) < 2) {
            return $words[0] ?? '';
        }
        $final = array_pop($words);

        return implode(', ', $words) . ' ' . $last . ' ' . $final;
    }

    private static function sameHost(string $url, string $other): bool
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST)) === strtolower((string) parse_url($other, PHP_URL_HOST));
    }
}
