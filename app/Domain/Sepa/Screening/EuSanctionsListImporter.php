<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Models\SepaSanctionsList;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Carbon;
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

    public function __construct(private readonly SanctionsListStore $store)
    {
    }

    public function importFromUrl(): string
    {
        $url = trim((string) config('sepa.screening.eu.url', ''));

        return $this->store->download(
            $url !== '' ? $url : self::DEFAULT_URL,
            'EU sanctions list',
            (int) config('sepa.screening.eu.timeout_seconds', 120),
            (int) config('sepa.screening.eu.max_bytes', 209715200),
            fn (string $path): string => $this->importFile($path),
        );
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

        // A list imported before amendment dates were kept is read again
        // once, so its entries get them (ListEntryFingerprints).
        return $this->store->store(
            SepaSanctionsList::SOURCE_EU,
            $header,
            $entities,
            $rows,
            static fn (SepaSanctionsList $active): bool => ListEntryFingerprints::listHasAmendmentDates($active->id),
        );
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
}
