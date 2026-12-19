<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Console\Commands\UserBlockCommand;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Services\ClearanceReview;
use App\Domain\Sepa\Services\SepaApprovals;
use Illuminate\Console\Command;

/**
 * Renew a clearance of the sanctions check after reviewing it again (legal
 * review of 2026-12-18, point M7). While the second approval is required,
 * this only asks for it: the administrator confirms the request in the admin
 * panel, and another administrator with the compliance officer role
 * approves it there.
 */
final class RenewScreeningClearance extends Command
{
    protected $signature = 'sepa:renew-clearance
                            {clearance : The id of the allow-list entry (see sepa:revoke-clearance --list)}
                            {--note= : What was compared, and why it is still another person}
                            {--operator-email= : The admin who reviewed it}';

    protected $description = 'Renew a SEPA sanctions clearance after review';

    public function handle(SepaApprovals $approvals, ClearanceReview $review): int
    {
        $operator = UserBlockCommand::operator((string) $this->option('operator-email'));
        if ($operator === null) {
            $this->error('--operator-email must name an admin.');

            return self::FAILURE;
        }

        $clearance = SepaScreeningClearance::query()->find((int) $this->argument('clearance'));
        if (! $clearance instanceof SepaScreeningClearance) {
            $this->error('No allow-list entry has this id. Run sepa:revoke-clearance --list to see them.');

            return self::FAILURE;
        }

        $note = trim((string) $this->option('note'));

        try {
            if (SepaApprovals::required()) {
                $approval = $approvals->request(SepaApprovals::RENEW_CLEARANCE, $clearance, $note, $operator, SepaApprovals::VIA_CONSOLE);
                $this->info("The renewal waits for a second approval (request {$approval->uuid}). " . SepaApprovals::CONSOLE_TEXT);

                return self::SUCCESS;
            }

            $review->renew($clearance, $operator, $note);
        } catch (SepaOperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('The clearance is renewed and due for review again in ' . config('sepa.screening.clearance_review_months', 12) . ' months.');

        return self::SUCCESS;
    }
}
