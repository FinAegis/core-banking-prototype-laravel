<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Console\Commands\UserBlockCommand;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Services\SepaRecallService;
use Illuminate\Console\Command;

/**
 * Record the payee's answer to a recall we received: accept sends the money
 * back, refuse answers with a camt.029.
 */
final class AnswerRecall extends Command
{
    protected $description = 'Accept or refuse a SEPA recall that another bank sent us';

    public function __construct()
    {
        // The refusal reasons come from the one list in SepaRecallService.
        $this->signature = 'sepa:answer-recall
                            {exception : The case id (uuid) from sepa:exceptions}
                            {decision : accept or refuse}
                            {--reason= : For a refusal, one of ' . SepaRecallService::refusalReasonList() . ' (default CUST)}
                            {--operator-email= : The admin who records the decision}';

        parent::__construct();
    }

    public function handle(SepaRecallService $recalls): int
    {
        $operator = UserBlockCommand::operator((string) $this->option('operator-email'));
        if ($operator === null) {
            $this->error('--operator-email must name an admin.');

            return self::FAILURE;
        }

        $decision = (string) $this->argument('decision');
        if (! in_array($decision, ['accept', 'refuse'], true)) {
            $this->error('The decision must be accept or refuse.');

            return self::FAILURE;
        }

        $case = SepaException::query()->where('uuid', (string) $this->argument('exception'))->first();
        if (! $case instanceof SepaException) {
            $this->error('No case has this id.');

            return self::FAILURE;
        }

        $reason = $this->option('reason');

        try {
            $done = $recalls->answerIncoming($case, $decision === 'accept', is_string($reason) && $reason !== '' ? strtoupper($reason) : null, $operator);
        } catch (SepaOperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (TransportException $e) {
            $this->error('The answer could not be sent: ' . $e->getMessage() . ' The case stays open. Run the same command again to finish it.');

            return self::FAILURE;
        }

        if (! $done) {
            $this->warn('Nothing was done. ' . ($case->refresh()->note ?? 'The case is already resolved.'));

            return self::FAILURE;
        }

        $this->info('The answer was sent and the case is resolved.');

        return self::SUCCESS;
    }
}
