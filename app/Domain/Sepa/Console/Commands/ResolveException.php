<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Console\Commands\UserBlockCommand;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use Illuminate\Console\Command;

/**
 * Close a case after the operator has dealt with it. A note saying what was
 * done is required.
 */
final class ResolveException extends Command
{
    protected $signature = 'sepa:resolve-exception
                            {exception : The case id (uuid) from sepa:exceptions}
                            {--note= : What was checked or done}
                            {--operator-email= : The admin who closes the case}';

    protected $description = 'Resolve a case in the SEPA operator exception queue';

    public function handle(SepaExceptionQueue $queue): int
    {
        $operator = UserBlockCommand::operator((string) $this->option('operator-email'));
        if ($operator === null) {
            $this->error('--operator-email must name an admin.');

            return self::FAILURE;
        }

        $note = trim((string) $this->option('note'));
        if ($note === '') {
            $this->error('--note must say what was checked or done.');

            return self::FAILURE;
        }

        $case = SepaException::query()->where('uuid', (string) $this->argument('exception'))->first();
        if (! $case instanceof SepaException) {
            $this->error('No case has this id.');

            return self::FAILURE;
        }

        try {
            $resolved = $queue->resolve($case, $operator, $note);
        } catch (SepaOperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! $resolved) {
            $this->warn('This case was already resolved.');

            return self::FAILURE;
        }

        $this->info('The case is resolved.');

        return self::SUCCESS;
    }
}
