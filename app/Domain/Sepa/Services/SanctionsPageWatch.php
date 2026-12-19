<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaWatchedPage;
use DOMDocument;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Watches the sanctions lists that exist only as a table on a web page
 * (legal review of 2026-12-18, point M5). Their people are entered by hand
 * (ManualDesignations), so a change of the table opens a task and pages the
 * person on call. The first check only stores the table. A page that cannot
 * be read pages once while it keeps failing; it stops no payment, because
 * the entries by hand stay in force.
 */
final class SanctionsPageWatch
{
    public const string CASE_TYPE = 'sanctions_list_page_changed';

    private const string PAGE_PATH = 'admin/sepa-exceptions';

    public function __construct(
        private readonly SepaExceptionQueue $queue,
        private readonly SepaOnCall $onCall,
    ) {
    }

    /**
     * @param array{url?: mixed, title?: mixed} $settings
     *
     * @return string "first", "unchanged", "changed" or "failed"
     */
    public function check(string $page, array $settings): string
    {
        $url = trim((string) ($settings['url'] ?? ''));
        $title = (string) ($settings['title'] ?? 'sanctions list');
        $row = SepaWatchedPage::query()->firstOrNew(['page' => $page], ['url' => $url]);
        $row->url = $url;

        try {
            $text = $this->tableText($url);
        } catch (Throwable $e) {
            Log::warning('SEPA: a sanctions list page could not be read.', ['page' => $page, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            if ($row->failing_since === null) {
                $sent = $this->onCall->page('The page of the ' . $title . ' could not be read. The entries entered by hand stay in force. Check the page by hand until this check works again.', self::PAGE_PATH);
                if ($sent) {
                    $row->failing_since = now();
                }
            }
            $row->save();

            return 'failed';
        }

        $hash = hash('sha256', $text);
        $previous = $row->content;
        $first = $row->content_hash === null;
        $changed = ! $first && ! hash_equals((string) $row->content_hash, $hash);

        $row->forceFill([
            'content_hash'  => $hash,
            'content'       => $text,
            'checked_at'    => now(),
            'failing_since' => null,
            'changed_at'    => $changed ? now() : $row->changed_at,
        ])->save();

        if ($first) {
            return 'first';
        }
        if (! $changed) {
            return 'unchanged';
        }

        // One open task per version of the table, so a page that switches
        // between two versions pages the person on call once for each. A
        // version whose task was resolved earlier opens a new one, because
        // the entries by hand may have been changed since.
        $open = SepaException::query()
            ->where('type', self::CASE_TYPE)
            ->where('status', SepaException::OPEN)
            ->whereNull('sepa_payment_id')
            ->whereNested(fn (QueryBuilder $query) => $query->where('details->page', $page)->where('details->content_hash', $hash))
            ->exists();
        if (! $open) {
            $this->queue->open(self::CASE_TYPE, null, [
                'content_hash' => $hash,
                'page'         => $page,
                'title'        => $title,
                'url'          => $url,
                'text'         => mb_substr($text, 0, 4000),
                'previous'     => mb_substr((string) $previous, 0, 4000),
            ]);
            $this->onCall->page('The page of the ' . $title . ' changed. Check the page, and enter or retire the entries by hand so that they match it.', self::PAGE_PATH);
        }

        return 'changed';
    }

    /**
     * The text of every table on the page, with the whitespace made even,
     * so that scripts and dates elsewhere on the page do not count.
     */
    private function tableText(string $url): string
    {
        if ($url === '' || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('The page address must start with https.');
        }

        $response = Http::timeout(30)->withUserAgent('FinAegis sanctions list check')->get($url);
        if ($response->status() !== 200) {
            throw new RuntimeException("The server answered {$response->status()}.");
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadHTML('<?xml encoding="UTF-8">' . $response->body(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $loaded) {
            throw new RuntimeException('The page could not be read as HTML.');
        }

        $tables = [];
        foreach ($document->getElementsByTagName('table') as $table) {
            $tables[] = trim((string) preg_replace('/\s+/u', ' ', $table->textContent));
        }
        $text = trim(implode("\n", array_filter($tables, fn (string $table): bool => $table !== '')));
        if ($text === '') {
            throw new RuntimeException('The page has no table.');
        }

        return $text;
    }
}
