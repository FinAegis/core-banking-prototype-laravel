<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Console\Commands\UserBlockCommand;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Services\CustomerScreening;
use Illuminate\Console\Command;

/**
 * Revoke an allow-list entry of the sanctions check, for example when the
 * check behind it was wrong. The entry stops counting at once: a customer
 * it covered is checked again right away, and a payee it covered is
 * checked again at their next payment. --list shows the entries in force.
 */
final class RevokeScreeningClearance extends Command
{
    protected $signature = 'sepa:revoke-clearance
                            {clearance? : The id of the allow-list entry (see --list)}
                            {--list : Show the allow-list entries in force}
                            {--note= : Why the entry is revoked}
                            {--operator-email= : The admin who revokes it}';

    protected $description = 'Revoke an allow-list entry of the SEPA sanctions check';

    public function handle(CustomerScreening $screening): int
    {
        if ((bool) $this->option('list')) {
            $this->table(
                ['Id', 'Kind', 'Name', 'List entry', 'Matched name', 'Cleared at', 'Review due', 'In force'],
                SepaScreeningClearance::query()->whereNull('revoked_at')->orderBy('id')->get()
                    ->map(fn (SepaScreeningClearance $entry): array => [
                        $entry->id,
                        $entry->kind,
                        $entry->subject_name,
                        $entry->entity_key,
                        $entry->matched_name,
                        $entry->created_at?->toDateTimeString(),
                        $entry->review_due_at?->toDateString(),
                        $entry->suspended_at === null ? 'yes' : 'suspended (' . str_replace('_', ' ', (string) $entry->suspension_reason) . ')',
                    ])->all(),
            );

            return self::SUCCESS;
        }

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

        try {
            $screening->revokeClearance($clearance, $operator, (string) $this->option('note'));
        } catch (SepaOperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('The allow-list entry is revoked. The sanctions check no longer lets this match pass.');

        return self::SUCCESS;
    }
}
