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
 * Imports the United Nations Security Council Consolidated List (legal
 * review of 2026-12-18, point M5). Its sanctions apply in Lithuania in full
 * and directly (Law on International Sanctions, Article 6(2)).
 *
 * The file is rebuilt every day even when no entry changed, so a version is
 * known by a hash of its entries, not by the date of the file.
 */
final class UnSanctionsListImporter
{
    /** The public address the Security Council links to; it needs no key. */
    public const string DEFAULT_URL = 'https://scsanctions.un.org/resources/xml/en/consolidated.xml';

    private const string WHAT = 'United Nations sanctions list';

    public function __construct(private readonly SanctionsListStore $store)
    {
    }

    public function importFromUrl(): string
    {
        $url = trim((string) config('sepa.screening.un.url', ''));

        return $this->store->download(
            $url !== '' ? $url : self::DEFAULT_URL,
            self::WHAT,
            (int) config('sepa.screening.un.timeout_seconds', 120),
            (int) config('sepa.screening.un.max_bytes', 52428800),
            fn (string $path): string => $this->importFile($path),
        );
    }

    /**
     * @return string "imported" or "unchanged"
     */
    public function importFile(string $path): string
    {
        [$generatedAt, $entities, $rows] = $this->read($path);

        $minimum = max(1, (int) config('sepa.screening.un.min_entities', 500));
        if ($entities < $minimum) {
            throw new RuntimeException('The ' . self::WHAT . " file holds too few entries ({$entities}, at least {$minimum} expected), so it was not imported.");
        }

        return $this->store->store(
            SepaSanctionsList::SOURCE_UN,
            ['global_file_id' => SanctionsListStore::contentId('un-', $rows), 'generated_at' => $generatedAt],
            $entities,
            $rows,
        );
    }

    /**
     * @return array{0: ?Carbon, 1: int, 2: list<array{entity_id: string, eu_reference: ?string, subject_type: string, whole_name: string, normalised: string, strong: bool, birth_dates: ?string, amended_on: ?string}>}
     */
    private function read(string $path): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader();

        try {
            if (! is_readable($path) || ! $reader->open($path, null, LIBXML_NONET)) {
                throw new RuntimeException('The ' . self::WHAT . ' file could not be opened.');
            }

            $root = false;
            $generatedAt = null;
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
                    if ($reader->localName !== 'CONSOLIDATED_LIST' || $reader->namespaceURI !== '') {
                        throw new RuntimeException('The file is not the United Nations Security Council sanctions list.');
                    }
                    $root = true;
                    $generated = trim((string) $reader->getAttribute('dateGenerated'));
                    $generatedAt = $generated !== '' ? Carbon::parse($generated)->utc() : null;

                    continue;
                }

                if ($reader->depth === 2 && in_array($reader->localName, ['INDIVIDUAL', 'ENTITY'], true)) {
                    $node = $reader->expand($document);
                    if (! $node instanceof DOMElement) {
                        throw new RuntimeException('An entry in the ' . self::WHAT . ' file could not be read.');
                    }
                    $entities++;
                    array_push($rows, ...$this->names($node));
                }
            }

            if (libxml_get_errors() !== [] || ! $root || ! $closed) {
                throw new RuntimeException('The ' . self::WHAT . ' file is broken or incomplete, so it was not imported.');
            }

            return [$generatedAt, $entities, $rows];
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException('The ' . self::WHAT . ' file is broken or incomplete, so it was not imported.', 0, $e);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * The names of one entry. The name made of the name parts and the
     * aliases of good quality are strong. The name in the original script and
     * aliases of low quality are weak, so they hit only when the words are
     * the same.
     *
     * @return list<array{entity_id: string, eu_reference: ?string, subject_type: string, whole_name: string, normalised: string, strong: bool, birth_dates: ?string, amended_on: ?string}>
     */
    private function names(DOMElement $entry): array
    {
        $person = $entry->localName === 'INDIVIDUAL';
        $id = self::text($entry, 'DATAID');
        if ($id === '') {
            throw new RuntimeException('An entry in the ' . self::WHAT . ' file has no record id.');
        }
        $reference = self::text($entry, 'REFERENCE_NUMBER');

        $parts = [];
        foreach (['FIRST_NAME', 'SECOND_NAME', 'THIRD_NAME', 'FOURTH_NAME'] as $part) {
            $value = self::text($entry, $part);
            // The list writes "na" where a name part is not known.
            if ($value !== '' && strcasecmp($value, 'na') !== 0) {
                $parts[] = $value;
            }
        }

        $names = [[implode(' ', $parts), true], [self::text($entry, 'NAME_ORIGINAL_SCRIPT'), false]];
        foreach (self::children($entry, $person ? 'INDIVIDUAL_ALIAS' : 'ENTITY_ALIAS') as $alias) {
            $names[] = [self::text($alias, 'ALIAS_NAME'), strcasecmp(self::text($alias, 'QUALITY'), 'Low') !== 0];
        }

        $birthDates = $person ? self::birthDates($entry) : null;
        $amendedOn = self::lastUpdate($entry);
        $rows = [];
        $seen = [];
        foreach ($names as [$field, $fieldStrong]) {
            foreach (self::variants($field, $fieldStrong) as [$whole, $compared, $strong]) {
                $normalised = SanctionsNameNormaliser::normalise($compared);
                if ($normalised === '') {
                    continue;
                }
                if (isset($seen[$normalised])) {
                    // The same name met again as a strong name counts as strong.
                    $rows[$seen[$normalised]]['strong'] = $rows[$seen[$normalised]]['strong'] || $strong;

                    continue;
                }
                $seen[$normalised] = count($rows);
                $rows[] = [
                    'entity_id'    => mb_substr($id, 0, 50),
                    'eu_reference' => $reference !== '' ? mb_substr($reference, 0, 50) : null,
                    'subject_type' => $person ? 'person' : 'enterprise',
                    'whole_name'   => mb_substr($whole, 0, 500),
                    'normalised'   => mb_substr($normalised, 0, 500),
                    'strong'       => $strong,
                    'birth_dates'  => $birthDates,
                    'amended_on'   => $amendedOn,
                ];
            }
        }

        return $rows;
    }

    /**
     * The names one name field holds. The list joins several names with a
     * semicolon and adds acronyms in brackets, as in "ALLIANCE FLEUVE CONGO
     * (AFC)". Each part is a name of its own, also without the brackets, and
     * the text in brackets is a weak name, which hits only when the words are
     * the same.
     *
     * @return list<array{0: string, 1: string, 2: bool}> the name as written, the name compared, strong
     */
    private static function variants(string $field, bool $strong): array
    {
        $variants = [];
        foreach (explode(';', $field) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $variants[] = [$part, $part, $strong];
            if (preg_match_all('/\(([^()]*)\)/u', $part, $brackets) > 0) {
                $variants[] = [$part, (string) preg_replace('/\([^()]*\)/u', ' ', $part), $strong];
                foreach ($brackets[1] as $inside) {
                    $variants[] = [$part, $inside, false];
                }
            }
        }

        return $variants;
    }

    /**
     * The birth dates as SanctionsBirthDates tokens. A date given only as a
     * note (for example in another calendar) cannot be read and becomes "?",
     * so it rules nobody out.
     */
    private static function birthDates(DOMElement $entry): ?string
    {
        $tokens = [];
        foreach (self::children($entry, 'INDIVIDUAL_DATE_OF_BIRTH') as $date) {
            $circa = strtoupper(self::text($date, 'TYPE_OF_DATE')) === 'APPROXIMATELY' ? '~' : '';
            $from = self::text($date, 'FROM_YEAR');
            $to = self::text($date, 'TO_YEAR');
            $full = substr(self::text($date, 'DATE'), 0, 10);
            $year = self::text($date, 'YEAR');

            if (preg_match('/^\d{4}$/', $from) === 1 && preg_match('/^\d{4}$/', $to) === 1) {
                $token = $circa . $from . '..' . $to;
            } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $full) === 1) {
                $token = $circa . $full;
            } elseif (preg_match('/^\d{4}$/', $year) === 1) {
                $token = $circa . $year;
            } else {
                $token = '?';
            }
            $tokens[$token] = true;
        }

        return $tokens === [] ? null : mb_substr(implode(',', array_keys($tokens)), 0, 1000);
    }

    /**
     * The latest of the entry's update dates and its listing date.
     */
    private static function lastUpdate(DOMElement $entry): ?string
    {
        $dates = [self::text($entry, 'LISTED_ON')];
        foreach (self::children($entry, 'LAST_DAY_UPDATED') as $updated) {
            foreach (self::children($updated, 'VALUE') as $value) {
                $dates[] = trim($value->textContent);
            }
        }

        $latest = null;
        foreach ($dates as $date) {
            $date = substr($date, 0, 10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && ($latest === null || $date > $latest)) {
                $latest = $date;
            }
        }

        return $latest;
    }

    /**
     * @return list<DOMElement>
     */
    private static function children(DOMElement $parent, string $name): array
    {
        $found = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $name) {
                $found[] = $child;
            }
        }

        return $found;
    }

    private static function text(DOMElement $parent, string $name): string
    {
        $child = self::children($parent, $name)[0] ?? null;

        return $child === null ? '' : trim($child->textContent);
    }
}
