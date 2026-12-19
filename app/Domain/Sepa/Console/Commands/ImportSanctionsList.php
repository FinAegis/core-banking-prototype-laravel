<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Screening\EuSanctionsListImporter;
use App\Domain\Sepa\Services\ClearanceReview;
use App\Domain\Sepa\Services\CustomerScreening;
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

    public function handle(EuSanctionsListImporter $importer, CustomerScreening $customers, ClearanceReview $review): int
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
            Log::critical('SEPA: the EU sanctions list import failed. The active list stays; after 48 hours without a successful check every SEPA payment stops.', [
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }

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
}
