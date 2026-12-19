<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Services\SanctionsPageWatch;
use Illuminate\Console\Command;

/**
 * Checks the sanctions lists that exist only as a table on a web page, such
 * as the terrorism list of the Financial Crime Investigation Service. Runs
 * only while SEPA is on with SEPA_SCREENING_PROVIDER=eu.
 */
final class WatchSanctionsPages extends Command
{
    protected $signature = 'sepa:sanctions-watch';

    protected $description = 'Check the sanctions list pages whose people are entered by hand';

    public function handle(SanctionsPageWatch $watch): int
    {
        if (! (bool) config('sepa.enabled', false) || config('sepa.screening.provider') !== 'eu') {
            return self::SUCCESS;
        }

        $failed = false;
        foreach ((array) config('sepa.screening.watched_pages', []) as $page => $settings) {
            $outcome = $watch->check((string) $page, is_array($settings) ? $settings : []);
            $failed = $failed || $outcome === 'failed';
            $this->info(match ($outcome) {
                'first'     => "The page {$page} was read for the first time.",
                'unchanged' => "The page {$page} has not changed.",
                'changed'   => "The page {$page} changed. A task was opened and the person on call was paged.",
                default     => "The page {$page} could not be read.",
            });
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
