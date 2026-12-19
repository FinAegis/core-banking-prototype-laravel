<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Services\ClearanceReview;
use Illuminate\Console\Command;

/**
 * Review the allow-list of the sanctions check (legal review of 2026-12-18,
 * point M7): suspend a clearance whose list entry changed or whose yearly
 * review is overdue, and open a case thirty days before the review is due.
 * Runs every day and after every changed EU list.
 */
final class ReviewScreeningClearances extends Command
{
    protected $signature = 'sepa:review-clearances';

    protected $description = 'Review the SEPA sanctions clearances';

    public function handle(ClearanceReview $review): int
    {
        if (! (bool) config('sepa.enabled', false)) {
            return self::SUCCESS;
        }

        $counts = $review->run();
        $this->info(sprintf(
            'The clearances were reviewed. %d were suspended, %d are due for review soon, and %d older ones got the fingerprint of their list entry.',
            $counts['suspended'],
            $counts['due'],
            $counts['fingerprinted'],
        ));

        return self::SUCCESS;
    }
}
