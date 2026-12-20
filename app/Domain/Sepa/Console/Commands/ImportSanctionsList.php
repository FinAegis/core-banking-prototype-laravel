<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Screening\EuSanctionsListImporter;
use App\Domain\Sepa\Screening\LtSanctionsListImporter;
use App\Domain\Sepa\Screening\OpenSanctionsImporter;
use App\Domain\Sepa\Screening\SanctionsListSources;
use App\Domain\Sepa\Screening\UnSanctionsListImporter;
use App\Domain\Sepa\Services\ClearanceReview;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\SanctionsReports;
use App\Domain\Sepa\Services\SepaOnCall;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Imports the sanctions lists for SEPA screening: the European Union list,
 * the United Nations Security Council list and the list of the Financial
 * Crime Investigation Service, and the OpenSanctions data when the
 * institution chose it (sepa.screening.lists). On the schedule it runs
 * only while SEPA is on with SEPA_SCREENING_PROVIDER=eu; --file imports a
 * downloaded copy of one list at any time. A list that fails does not stop
 * the others, and each one pages the person on call on its own.
 */
final class ImportSanctionsList extends Command
{
    protected $signature = 'sepa:sanctions-import
                            {--list= : Import only this list: eu, un, lt or os (every configured list when left out)}
                            {--file= : Import this downloaded file of one list (the --list option, or the European Union list)}';

    protected $description = 'Import the sanctions lists for SEPA screening';

    /** Set while scheduled imports of the European Union list fail, so the person on call is paged once. */
    public const string FAILING_KEY = 'sepa:sanctions-import:failing';

    /** Set once the person on call was told that the European Union list is too old. */
    public const string STALE_KEY = 'sepa:sanctions-import:stale';

    private const string PAGE_PATH = 'admin/sepa-exceptions';

    /** Who publishes each list, for the summary after an import. */
    private const array PUBLISHERS = [
        'eu' => 'The European Commission publishes it as the consolidated list of financial sanctions of the European Union.',
        'un' => 'The United Nations Security Council publishes it as its consolidated sanctions list.',
        'lt' => 'The Financial Crime Investigation Service of Lithuania publishes it as its list of companies that sanctioned persons own or control.',
        'os' => 'OpenSanctions publishes it from the European Union, United Nations and Lithuanian lists, with the companies their entries own or control.',
    ];

    public function handle(CustomerScreening $customers, ClearanceReview $review, SepaOnCall $onCall): int
    {
        $file = $this->option('file');
        $file = is_string($file) && $file !== '' ? $file : null;
        $only = $this->option('list');
        $only = is_string($only) && $only !== '' ? strtolower($only) : null;
        if ($only !== null && ! isset(SanctionsListSources::LISTS[$only])) {
            $this->error('There is no sanctions list called ' . $only . '. The lists are eu, un, lt and os.');

            return self::FAILURE;
        }

        if ($file === null && (! (bool) config('sepa.enabled', false) || config('sepa.screening.provider') !== 'eu')) {
            $this->info('No list was imported, because SEPA screening against the sanctions lists is off. The --file option imports a downloaded copy anyway.');

            return self::SUCCESS;
        }

        $lists = $file !== null || $only !== null
            ? [$only ?? 'eu']
            : array_values(array_filter(SanctionsListSources::configured(), fn (string $list): bool => isset(SanctionsListSources::LISTS[$list])));

        // An hour: the OpenSanctions file is large.
        $lock = Cache::lock('sepa:sanctions-import', 3600);
        if (! $lock->get()) {
            $this->error('Another import of the sanctions list is running.');

            return self::FAILURE;
        }

        $imported = false;
        $failed = false;
        try {
            foreach ($lists as $list) {
                $outcome = $this->import($list, $file, $onCall);
                $failed = $failed || $outcome === null;
                $imported = $imported || $outcome === 'imported';
            }
        } finally {
            $lock->release();
        }

        // Our own customers are checked right after every list change
        // (Regulation (EU) No 260/2012, Article 5d(1)).
        if ($imported && (bool) config('sepa.enabled', false) && config('sepa.screening.provider') === 'eu') {
            // Clearances whose list entry changed are suspended first, so the
            // customers they covered are screened without them (point M7).
            $reviewed = $review->run();
            $this->info(sprintf('%d clearances were suspended for review, because their list entry changed.', $reviewed['suspended']));
            $counts = $customers->screenAll('list_import');
            $this->info(sprintf('Customers checked against the new lists: %d clear, %d on a list, %d not checked.', $counts['clear'], $counts['hit'], $counts['unavailable']));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    public static function failingKey(string $list): string
    {
        return $list === 'eu' ? self::FAILING_KEY : self::FAILING_KEY . ':' . $list;
    }

    public static function staleKey(string $list): string
    {
        return $list === 'eu' ? self::STALE_KEY : self::STALE_KEY . ':' . $list;
    }

    /**
     * @return string|null "imported", "unchanged", or null when the import failed
     */
    private function import(string $list, ?string $file, SepaOnCall $onCall): ?string
    {
        $title = SanctionsListSources::LISTS[$list]['title'];
        $importer = match ($list) {
            'un'    => $this->laravel->make(UnSanctionsListImporter::class),
            'lt'    => $this->laravel->make(LtSanctionsListImporter::class),
            'os'    => $this->laravel->make(OpenSanctionsImporter::class),
            default => $this->laravel->make(EuSanctionsListImporter::class),
        };

        try {
            $outcome = $file !== null ? $importer->importFile($file) : $importer->importFromUrl();
        } catch (Throwable $e) {
            // A list that screening does not use yet (being set up, such as
            // the OpenSanctions data before it is added to
            // SEPA_SANCTIONS_LISTS) stops no payment, so nobody is paged.
            if (! in_array($list, SanctionsListSources::configured(), true)) {
                Log::warning("SEPA: the import of the {$title} failed. Screening does not use this list yet, so no payment stops.", [
                    'list'  => $list,
                    'error' => mb_substr($e->getMessage(), 0, 300),
                ]);
                $this->error($e->getMessage());

                return null;
            }
            Log::critical("SEPA: the import of the {$title} failed. The active list stays; after 25 hours without a successful check every SEPA payment stops.", [
                'list'  => $list,
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);
            if ($file === null) {
                $this->page($list, $onCall);
            }
            $this->error($e->getMessage());

            return null;
        }

        if (Cache::pull(self::failingKey($list)) !== null) {
            Log::info("SEPA: the import of the {$title} works again.");
        }
        Cache::forget(self::staleKey($list));

        $active = SepaSanctionsList::active(SanctionsListSources::LISTS[$list]['source']);
        $this->info(sprintf(
            '%s. The active list holds %d subjects and %d names, generated %s. %s',
            $outcome === 'imported' ? 'The new version of the ' . $title . ' is active' : 'The ' . $title . ' has not changed',
            $active === null ? 0 : $active->entity_count,
            $active === null ? 0 : $active->name_count,
            $active?->generated_at?->toDateTimeString() ?? 'at an unknown time',
            self::PUBLISHERS[$list],
        ));

        return $outcome;
    }

    /**
     * Page the person on call at the first failed import of a list (legal
     * review of 2026-12-18, point M6), and once more when the list becomes
     * too old to use. A page that could not be sent is tried at the next
     * failure.
     */
    private function page(string $list, SepaOnCall $onCall): void
    {
        $title = SanctionsListSources::LISTS[$list]['title'];
        $active = SepaSanctionsList::active(SanctionsListSources::LISTS[$list]['source']);
        $maxAge = SanctionsListSources::maxAgeHours($list);
        $checked = $active?->checked_at;
        $failing = self::failingKey($list);
        $stale = self::staleKey($list);

        if ($checked !== null && $checked->gte(now()->subHours($maxAge))) {
            if (Cache::add($failing, true, now()->addDays(3))) {
                $text = 'The import of the ' . $title . ' failed. Screening goes on with the list checked on ' . SanctionsReports::when($checked)
                    . '. The import is tried again every hour. If no import works by ' . SanctionsReports::when($checked->copy()->addHours($maxAge)) . ', every SEPA payment stops.';
                if (! $onCall->page($text, self::PAGE_PATH)) {
                    Cache::forget($failing);
                }
            }

            return;
        }

        Cache::put($failing, true, now()->addDays(3));
        if (Cache::add($stale, true, now()->addDays(3))) {
            $text = ($active === null
                ? 'There is no ' . $title . ' to screen against, so every SEPA payment stops.'
                : 'The ' . $title . ' is too old to use, so every SEPA payment stops.')
                . ' Run the command sepa:sanctions-import' . ($list === 'eu' ? '' : ' --list=' . $list) . ' on the server.'
                . ' If the download keeps failing, import a downloaded copy of the file with the --file option of that command.';
            if (! $onCall->page($text, self::PAGE_PATH)) {
                Cache::forget($stale);
            }
        }
    }
}
