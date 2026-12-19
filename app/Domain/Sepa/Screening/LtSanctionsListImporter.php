<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Models\SepaSanctionsList;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;
use XMLReader;

/**
 * Imports the list of companies that sanctioned persons own or control,
 * which the Lithuanian Financial Crime Investigation Service publishes and
 * whose orders are binding (legal review of 2026-12-18, point M5).
 *
 * The address of the file changes with every upload, so it is read from the
 * service's list page, and only a link to the page's own website over a
 * secure connection is followed. Only an official, full publication is
 * imported. A version is known by a hash of its entries.
 */
final class LtSanctionsListImporter
{
    /**
     * Legal forms the name normaliser keeps (it drops UAB and AB), so that a
     * company is also found by its name alone.
     */
    private const array LEGAL_FORMS = ['SIA', 'AS', 'OU', 'MB', 'IJ', 'VSI', 'TUB', 'KUB', 'SP', 'ZOO'];

    private const array DESCRIPTIVE_WORDS = ['PREKYBOS NAMAI'];

    public const string NAMESPACE = 'urn:lt:fntt:sanctions-list:1';

    public const string DEFAULT_PAGE_URL = 'https://fntt.lrv.lt/lt/tarptautines-finansines-sankcijos/sankcionuotu-asmenu-sarasas/';

    private const string WHAT = 'list of the Financial Crime Investigation Service';

    /** Statuses that clearly say a subject is no longer on the list. */
    private const array REMOVED = ['REMOVED', 'DELISTED', 'INACTIVE', 'REVOKED', 'EXPIRED', 'DELETED', 'CANCELLED', 'ARCHIVED'];

    public function __construct(private readonly SanctionsListStore $store)
    {
    }

    public function importFromUrl(): string
    {
        $timeout = (int) config('sepa.screening.lt.timeout_seconds', 60);
        $url = trim((string) config('sepa.screening.lt.url', ''));
        if ($url === '') {
            $url = $this->fileLink($timeout);
        }

        return $this->store->download(
            $url,
            self::WHAT,
            $timeout,
            (int) config('sepa.screening.lt.max_bytes', 10485760),
            fn (string $path): string => $this->importFile($path),
        );
    }

    /**
     * @return string "imported" or "unchanged"
     */
    public function importFile(string $path): string
    {
        [$generatedAt, $entities, $rows] = $this->read($path);

        $minimum = max(1, (int) config('sepa.screening.lt.min_entities', 1));
        if ($entities < $minimum) {
            throw new RuntimeException('The ' . self::WHAT . " file holds too few entries ({$entities}, at least {$minimum} expected), so it was not imported.");
        }

        return $this->store->store(
            SepaSanctionsList::SOURCE_LT,
            ['global_file_id' => SanctionsListStore::contentId('lt-', $rows), 'generated_at' => $generatedAt],
            $entities,
            $rows,
        );
    }

    /**
     * The address of the full XML file, from the service's list page.
     */
    private function fileLink(int $timeout): string
    {
        $page = trim((string) config('sepa.screening.lt.page_url', ''));
        if ($page === '') {
            $page = self::DEFAULT_PAGE_URL;
        }
        $host = (string) parse_url($page, PHP_URL_HOST);

        try {
            $response = Http::timeout(max(1, $timeout))->withUserAgent('FinAegis sanctions list import')->get($page);
        } catch (Throwable $e) {
            throw new RuntimeException('The list page of the Financial Crime Investigation Service could not be read: ' . mb_substr($e->getMessage(), 0, 200), 0, $e);
        }
        if ($response->status() !== 200) {
            throw new RuntimeException("The list page of the Financial Crime Investigation Service could not be read: the server answered {$response->status()}.");
        }

        preg_match_all('/href\s*=\s*["\']([^"\']*fntt-sanctions-list_FULL\.xml)["\']/i', $response->body(), $matches);
        foreach ($matches[1] as $link) {
            $link = html_entity_decode($link, ENT_QUOTES | ENT_HTML5);
            if (str_starts_with($link, '/') && ! str_starts_with($link, '//')) {
                $link = 'https://' . $host . $link;
            }
            if (parse_url($link, PHP_URL_SCHEME) === 'https' && parse_url($link, PHP_URL_HOST) === $host && $host !== '') {
                return $link;
            }
        }

        throw new RuntimeException('The list page of the Financial Crime Investigation Service has no link to the list file on its own website. Check the page, and import a downloaded copy with the --file option if needed.');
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
            $publication = null;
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
                    if ($reader->localName !== 'SanctionsList' || $reader->namespaceURI !== self::NAMESPACE) {
                        throw new RuntimeException('The file is not the list of the Financial Crime Investigation Service.');
                    }
                    $root = true;

                    continue;
                }

                if ($reader->namespaceURI !== self::NAMESPACE) {
                    continue;
                }

                if ($reader->depth === 1 && $reader->localName === 'Publication') {
                    $node = $reader->expand($document);
                    if (! $node instanceof DOMElement) {
                        throw new RuntimeException('The publication details in the ' . self::WHAT . ' file could not be read.');
                    }
                    $publication = self::publication($node);

                    continue;
                }

                if ($reader->depth === 2 && $reader->localName === 'Subject') {
                    $node = $reader->expand($document);
                    if (! $node instanceof DOMElement) {
                        throw new RuntimeException('An entry in the ' . self::WHAT . ' file could not be read.');
                    }
                    if (in_array(strtoupper(trim($node->getAttribute('status'))), self::REMOVED, true)) {
                        continue;
                    }
                    $entities++;
                    array_push($rows, ...self::names($node));
                }
            }

            if (libxml_get_errors() !== [] || ! $root || ! $closed || $publication === null) {
                throw new RuntimeException('The ' . self::WHAT . ' file is broken or incomplete, so it was not imported.');
            }

            return [$publication, $entities, $rows];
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
     * Checks that the file is an official, full publication, and returns
     * its time.
     */
    private static function publication(DOMElement $publication): Carbon
    {
        if (strtoupper(self::text($publication, 'Status')) !== 'OFFICIAL') {
            throw new RuntimeException('The file is not an official publication of the ' . self::WHAT . ', so it was not imported.');
        }
        if (strtoupper(self::text($publication, 'DocumentType')) !== 'FULL') {
            throw new RuntimeException('The file is not the full ' . self::WHAT . ', so it was not imported.');
        }

        $time = self::text($publication, 'PublicationDateTime');
        try {
            return Carbon::parse($time)->utc();
        } catch (Throwable $e) {
            throw new RuntimeException('The ' . self::WHAT . ' file has no readable publication time, so it was not imported.', 0, $e);
        }
    }

    /**
     * Every name of a subject is strong, former names too, because payments
     * may still use them.
     *
     * @return list<array{entity_id: string, eu_reference: ?string, subject_type: string, whole_name: string, normalised: string, strong: bool, birth_dates: ?string, amended_on: ?string}>
     */
    private static function names(DOMElement $subject): array
    {
        $id = trim($subject->getAttribute('id'));
        if ($id === '') {
            throw new RuntimeException('An entry in the ' . self::WHAT . ' file has no id.');
        }
        $type = match (strtoupper(trim($subject->getAttribute('type')))) {
            'ENTITY'                                 => 'enterprise',
            'PERSON', 'INDIVIDUAL', 'NATURAL_PERSON' => 'person',
            default                                  => 'unknown',
        };
        $updated = substr(self::text($subject, 'LastUpdated'), 0, 10);
        $amendedOn = preg_match('/^\d{4}-\d{2}-\d{2}$/', $updated) === 1 ? $updated : null;

        $rows = [];
        $seen = [];
        foreach ($subject->getElementsByTagNameNS(self::NAMESPACE, 'Name') as $name) {
            $whole = trim($name->textContent);
            $normalised = SanctionsNameNormaliser::normalise($whole);
            // The list writes the legal form of a Latvian or Estonian company
            // and the words "trading house", which a payment often leaves out.
            foreach ([$normalised, self::withoutLegalForm($normalised)] as $compared) {
                if ($compared === '' || isset($seen[$compared])) {
                    continue;
                }
                $seen[$compared] = true;
                $rows[] = [
                    'entity_id'    => mb_substr($id, 0, 50),
                    'eu_reference' => mb_substr($id, 0, 50),
                    'subject_type' => $type,
                    'whole_name'   => mb_substr($whole, 0, 500),
                    'normalised'   => mb_substr($compared, 0, 500),
                    'strong'       => true,
                    'birth_dates'  => null,
                    'amended_on'   => $amendedOn,
                ];
            }
        }

        return $rows;
    }

    private static function withoutLegalForm(string $normalised): string
    {
        $text = ' ' . $normalised . ' ';
        foreach (self::DESCRIPTIVE_WORDS as $phrase) {
            $text = str_replace(' ' . $phrase . ' ', ' ', $text);
        }
        $words = array_filter(explode(' ', trim($text)), fn (string $word): bool => $word !== '' && ! in_array($word, self::LEGAL_FORMS, true));

        return implode(' ', $words);
    }

    private static function text(DOMElement $parent, string $name): string
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $name) {
                return trim($child->textContent);
            }
        }

        return '';
    }
}
