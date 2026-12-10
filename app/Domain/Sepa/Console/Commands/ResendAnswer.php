<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Console\Commands\UserBlockCommand;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Services\SepaOperatorActions;
use Illuminate\Console\Command;

/**
 * Send our stored answer to an ordinary incoming transfer again, from an
 * answer_not_sent case.
 */
final class ResendAnswer extends Command
{
    protected $signature = 'sepa:resend-answer
                            {exception : The case id (uuid) from sepa:exceptions}
                            {--operator-email= : The admin who sends it}';

    protected $description = 'Send a SEPA status answer that was not sent again';

    public function handle(SepaOperatorActions $actions): int
    {
        $operator = UserBlockCommand::operator((string) $this->option('operator-email'));
        if ($operator === null) {
            $this->error('--operator-email must name an admin.');

            return self::FAILURE;
        }

        $case = SepaException::query()->where('uuid', (string) $this->argument('exception'))->first();
        if (! $case instanceof SepaException) {
            $this->error('No case has this id.');

            return self::FAILURE;
        }

        try {
            $sent = $actions->resendAnswer($case, $operator);
        } catch (SepaOperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! $sent) {
            $this->warn('The answer could not be sent. The case stays open with the error in its note.');

            return self::FAILURE;
        }

        $this->info('The answer was sent and the case is resolved.');

        return self::SUCCESS;
    }
}
