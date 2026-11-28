<?php

declare(strict_types=1);

namespace App\Domain\Payment\Activities;

use App\Domain\Account\Services\AccountCreditService;
use Workflow\Activity;

/**
 * Credits a deposit. The reference comes from the workflow and this
 * activity's position in it, so a retry credits once.
 */
class CreditAccountActivity extends Activity
{
    public function execute(string $accountUuid, int $amount, string $currency): void
    {
        app(AccountCreditService::class)->credit(
            $accountUuid,
            $amount,
            $currency,
            "credit:payment:{$this->storedWorkflow->id}:{$this->index}"
        );
    }
}
