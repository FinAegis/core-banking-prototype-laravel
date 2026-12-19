<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaSanctionsName;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;
use XMLReader;

/**
 * Imports the EU consolidated sanctions list (Financial Sanctions Files, XML
 * 1.1, published by the European Commission).
 *
 * The whole file is read before anything is written, so a broken or cut-off
 * download never touches the active list. A file with the same globalFileId
 * as the active list only records the time of the check. A new file becomes
 * active in one transaction; the previous list is kept and older ones are
 * deleted.
 */
final class EuSanctionsListImporter
{
    public const string NAMESPACE = 'http://eu.europa.ec/fpi/fsd/export';

    /** The public download link of the European Commission (the token is public). */
    public const string DEFAULT_URL = 'https://webgate.ec.europa.eu/fsd/fsf/public/files/xmlFullSanctionsList_1_1/content?token=dG9rZW4tMjAxNw';

    private const int CHUNK = 1000;

    public function importFromUrl(): string
    {
        $url = trim((string) config('sepa.screening.eu.url', ''));
        if ($url === '') {
            $url = self::DEFAULT_URL;
        }

        $path = tempnam(sys_get_temp_dir(), 'sepa-eu-list');
        if ($path === false) {
            throw new RuntimeException('No temporary file could be made for the EU sanctions list.');
        }

        try {
            try {
                $response = Http::timeout(max(1, (int) config('sepa.screening.eu.timeout_seconds', 120)))
                    ->withUserAgent('FinAegis sanctions list import')
                    ->sink($path)
                    ->get($url);
            } catch (Throwable $e) {
                throw new RuntimeException('The EU sanctions list could not be downloaded: ' . mb_substr($e->getMessage(), 0, 200), 0, $e);
            }

            if ($response->status() !== 200) {
                throw new RuntimeException("The EU sanctions list could not be downloaded: the server answered {$response->status()}.");
            }

            clearstatcache(true, $path);
            $size = (int) filesize($path);
            if ($size === 0) {
                // A faked or unusual answer may not have been written to the sink.
                file_put_contents($path, $response->body());
                clearstatcache(true, $path);
                $size = (int) filesize($path);
            }

            $max = (int) config('sepa.screening.eu.max_bytes', 209715200);
            if ($size > $max) {
                throw new RuntimeException("The EU sanctions list file is larger than {$max} bytes, so it was not imported.");
            }

            return $this->importFile($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * @return string "imported" or "unchanged"
     */
    public function importFile(string $path): string
    {
        [$header, $entities, $rows] = $this->read($path);

        $minimum = max(1, (int) config('sepa.screening.eu.min_entities', 1000));
        if ($entities < $minimum) {
            throw new RuntimeException("The EU sanctions list file holds too few subjects ({$entities}, at least {$minimum} expected), so it was not imported.");
        }

        $active = SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU);
        // A list imported before amendment dates were kept is read again
        // once, so its entries get them (ListEntryFingerprints).
        if ($active !== null && $active->global_file_id === $header['global_file_id'] && ListEntryFingerprints::listHasAmendmentDates($active->id)) {
            $active->forceFill(['checked_at' => now()])->save();

            return 'unchanged';
        }

        $list = SepaSanctionsList::query()->create([
            'source'         => SepaSanctionsList::SOURCE_EU,
            'global_file_id' => $header['global_file_id'],
            'generated_at'   => $header['generated_at'],
            'entity_count'   => $entities,
            'name_count'     => count($rows),
            'status'         => SepaSanctionsList::IMPORTING,
        ]);

        try {
            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                SepaSanctionsName::query()->insert(array_map(
                    static fn (array $row): array => $row + ['list_id' => $list->id],
                    $chunk,
                ));
            }

            DB::transaction(function () use ($list): void {
                SepaSanctionsList::query()
                    ->where('source', SepaSanctionsList::SOURCE_EU)
                    ->where('status', SepaSanctionsList::ACTIVE)
                    ->update(['status' => SepaSanctionsList::SUPERSEDED]);

                $list->forceFill(['status' => SepaSanctionsList::ACTIVE, 'checked_at' => now()])->save();
            });
        } catch (Throwable $e) {
            $this->delete($list->id);

            throw $e;
        }

        $this->deleteOldLists($list->id);

        return 'imported';
    }

    /**
     * Reads and checks the whole file.
     *
     * @return array{0: array{global_file_id: string, generated_at: ?Carbon}, 1: int, 2: list<array{entity_id: string, eu_reference: ?string, subject_type: string, whole_name: string, normalised: string, strong: bool, birth_dates: ?string, amended_on: ?string}>}
     */
    private function read(string $path): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader();

        try {
            if (! is_readable($path) || ! $reader->open($path, null, LIBXML_NONET)) {
                throw new RuntimeException('The EU sanctions list file could not be opened.');
            }

            $header = null;
            $entities = 0;
            $rows = [];
            $closed = false;
            $document = new DOMDocument();

            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === 0) {
                    $closed = true;

                    continue;
                }

                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }

                if ($reader->depth === 0) {
                    if ($reader->localName !== 'export' || $reader->namespaceURI !== self::NAMESPACE) {
                        throw new RuntimeException('The file is not the EU sanctions list export.');
                    }

                    $id = trim((string) $reader->getAttribute('globalFileId'));
                    if ($id === '') {
                        throw new RuntimeException('The EU sanctions list file has no globalFileId.');
                    }
                    $generated = (string) $reader->getAttribute('generationDate');
                    $header = [
                        'global_file_id' => mb_substr($id, 0, 50),
                        'generated_at'   => $generated !== '' ? Carbon::parse($generated)->utc() : null,
                    ];

                    continue;
                }

                if ($reader->depth === 1 && $reader->localName === 'sanctionEntity' && $reader->namespaceURI === self::NAMESPACE) {
                    $node = $reader->expand($document);
                    if (! $node instanceof DOMElement) {
                        throw new RuntimeException('A subject in the EU sanctions list file could not be read.');
                    }
                    $entities++;
                    array_push($rows, ...$this->names($node));
                    // No next() here: read() walks on through the subject's
                    // children (ignored by depth). next() followed by read()
                    // skipped the following subject when no whitespace
                    // separated the two.
                }
            }

            if (libxml_get_errors() !== [] || $header === null || ! $closed) {
                throw new RuntimeException('The EU sanctions list file is broken or incomplete, so it was not imported.');
            }

            return [$header, $entities, $rows];
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable $e) {
            // A cut-off file makes the reader raise a warning mid-way.
            throw new RuntimeException('The EU sanctions list file is broken or incomplete, so it was not imported.', 0, $e);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @return list<array{entity_id: string, eu_reference: ?string, subject_type: string, whole_name: string, normalised: string, strong: bool, birth_dates: ?string, amended_on: ?string}>
     */
    private function names(DOMElement $entity): array
    {
        $type = 'unknown';
        foreach ($entity->getElementsByTagNameNS(self::NAMESPACE, 'subjectType') as $subjectType) {
            $type = mb_substr($subjectType->getAttribute('code'), 0, 20) ?: 'unknown';
            break;
        }

        $reference = trim($entity->getAttribute('euReferenceNumber'));
        $birthDates = SanctionsBirthDates::fromElements($entity->getElementsByTagNameNS(self::NAMESPACE, 'birthdate'));
        $amendedOn = self::lastAmendment($entity);
        $rows = [];
        foreach ($entity->getElementsByTagNameNS(self::NAMESPACE, 'nameAlias') as $alias) {
            $whole = trim($alias->getAttribute('wholeName'));
            $normalised = SanctionsNameNormaliser::normalise($whole);
            if ($normalised === '') {
                continue;
            }

            $rows[] = [
                'entity_id'    => mb_substr($entity->getAttribute('logicalId'), 0, 50),
                'eu_reference' => $reference !== '' ? mb_substr($reference, 0, 50) : null,
                'subject_type' => $type,
                'whole_name'   => mb_substr($whole, 0, 500),
                'normalised'   => mb_substr($normalised, 0, 500),
                'strong'       => $alias->getAttribute('strong') === 'true',
                'birth_dates'  => $birthDates,
                'amended_on'   => $amendedOn,
            ];
        }

        return $rows;
    }

    /**
     * The latest publication date among the regulations of an entry and of
     * its parts (names, birth dates): the date of its last amendment.
     */
    private static function lastAmendment(DOMElement $entity): ?string
    {
        $latest = null;
        foreach (['regulation', 'regulationSummary'] as $tag) {
            foreach ($entity->getElementsByTagNameNS(self::NAMESPACE, $tag) as $regulation) {
                $date = trim($regulation->getAttribute('publicationDate'));
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && ($latest === null || $date > $latest)) {
                    $latest = $date;
                }
            }
        }

        return $latest;
    }

    private function deleteOldLists(int $activeId): void
    {
        $keep = SepaSanctionsList::query()
            ->where('source', SepaSanctionsList::SOURCE_EU)
            ->where('status', SepaSanctionsList::SUPERSEDED)
            ->latest('id')
            ->value('id');

        SepaSanctionsList::query()
            ->where('source', SepaSanctionsList::SOURCE_EU)
            ->whereNotIn('id', array_filter([$activeId, $keep]))
            ->pluck('id')
            ->each(fn (int $id) => $this->delete($id));
    }

    private function delete(int $listId): void
    {
        SepaSanctionsName::query()->where('list_id', $listId)->delete();
        SepaSanctionsList::query()->whereKey($listId)->delete();
    }
}
