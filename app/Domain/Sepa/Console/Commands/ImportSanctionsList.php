<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Screening\EuSanctionsListImporter;
use App\Domain\Sepa\Services\ClearanceReview;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\SanctionsReports;
use App\Domain\Sepa\Services\SepaOnCall;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Imports the EU consolidated sanctions list for SEPA screening. On the
 * schedule it runs only while SEPA is on with SEPA_SCREENING_PROVIDER=eu;
 * --file imports a downloaded copy at any time.
 */
final class ImportSanctionsList extends Command
{
    protected $signature = 'sepa:sanctions-import {--file= : Import this downloaded file instead of the configured address}';

    protected $description = 'Import the EU consolidated sanctions list for SEPA screening';

    /** Set while scheduled imports fail, so the person on call is paged once. */
    public const string FAILING_KEY = 'sepa:sanctions-import:failing';

    /** Set once the person on call was told that the list is too old. */
    public const string STALE_KEY = 'sepa:sanctions-import:stale';

    private const string PAGE_PATH = 'admin/sepa-exceptions';

    private const string WHAT_TO_DO = ' Run the command sepa:sanctions-import on the server. If the download keeps failing, import a downloaded copy of the file with the --file option of that command.';

    public function handle(EuSanctionsListImporter $importer, CustomerScreening $customers, ClearanceReview $review, SepaOnCall $onCall): int
    {
        $file = $this->option('file');
        $file = is_string($file) && $file !== '' ? $file : null;

        if ($file === null && (! (bool) config('sepa.enabled', false) || config('sepa.screening.provider') !== 'eu')) {
            return self::SUCCESS;
        }

        $lock = Cache::lock('sepa:sanctions-import', 900);
        if (! $lock->get()) {
            $this->error('Another import of the sanctions list is running.');

            return self::FAILURE;
        }

        try {
            $outcome = $file !== null ? $importer->importFile($file) : $importer->importFromUrl();
        } catch (Throwable $e) {
            Log::critical('SEPA: the EU sanctions list import failed. The active list stays; after 25 hours without a successful check every SEPA payment stops.', [
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);
            if ($file === null) {
                $this->page($onCall);
            }
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }

        if (Cache::pull(self::FAILING_KEY) !== null) {
            Log::info('SEPA: the EU sanctions list import works again.');
        }
        Cache::forget(self::STALE_KEY);

        $list = SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU);
        $this->info(sprintf(
            '%s. The active list holds %d subjects and %d names, generated %s. Source: European Commission, EU consolidated list of financial sanctions.',
            $outcome === 'imported' ? 'The new list is active' : 'The list has not changed',
            $list === null ? 0 : $list->entity_count,
            $list === null ? 0 : $list->name_count,
            $list?->generated_at?->toDateTimeString() ?? 'at an unknown time',
        ));

        // Our own customers are checked right after every list change
        // (Regulation (EU) No 260/2012, Article 5d(1)).
        if ($outcome === 'imported' && (bool) config('sepa.enabled', false) && config('sepa.screening.provider') === 'eu') {
            // Clearances whose list entry changed are suspended first, so the
            // customers they covered are screened without them (point M7).
            $reviewed = $review->run();
            $this->info(sprintf('%d clearances were suspended for review, because their list entry changed.', $reviewed['suspended']));
            $counts = $customers->screenAll('list_import');
            $this->info(sprintf('Customers checked against the new list: %d clear, %d on the list, %d not checked.', $counts['clear'], $counts['hit'], $counts['unavailable']));
        }

        return self::SUCCESS;
    }

    /**
     * Page the person on call at the first failed import (legal review of
     * 2026-12-18, point M6), and once more when the list becomes too old to
     * use. A page that could not be sent is tried at the next failure.
     */
    private function page(SepaOnCall $onCall): void
    {
        $list = SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU);
        $maxAge = max(1, (int) config('sepa.screening.eu.max_age_hours', 25));
        $checked = $list?->checked_at;

        if ($checked !== null && $checked->gte(now()->subHours($maxAge))) {
            if (Cache::add(self::FAILING_KEY, true, now()->addDays(3))) {
                $text = 'The import of the European Union sanctions list failed. Screening goes on with the list checked on ' . SanctionsReports::when($checked)
                    . '. The import is tried again every hour. If no import works by ' . SanctionsReports::when($checked->copy()->addHours($maxAge)) . ', every SEPA payment stops.';
                if (! $onCall->page($text, self::PAGE_PATH)) {
                    Cache::forget(self::FAILING_KEY);
                }
            }

            return;
        }

        Cache::put(self::FAILING_KEY, true, now()->addDays(3));
        if (Cache::add(self::STALE_KEY, true, now()->addDays(3))) {
            $text = ($list === null
                ? 'There is no European Union sanctions list to screen against, so every SEPA payment stops.'
                : 'The European Union sanctions list is too old to use, so every SEPA payment stops.') . self::WHAT_TO_DO;
            if (! $onCall->page($text, self::PAGE_PATH)) {
                Cache::forget(self::STALE_KEY);
            }
        }
    }
}
