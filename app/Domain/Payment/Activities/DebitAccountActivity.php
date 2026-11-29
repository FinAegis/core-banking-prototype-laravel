<?php

declare(strict_types=1);

namespace App\Domain\Payment\Activities;

use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use Workflow\Activity;

/**
 * Debits a bank withdrawal through LedgerPostingService: the account's stream
 * decides whether it holds the amount, and the debit, the balance row and the
 * history row change together. The reference comes from the workflow and this
 * activity's position in it, so a retry debits once.
 */
class DebitAccountActivity extends Activity
{
    /**
     * @throws InsufficientFunds (non-retryable) when the account holds too little
     */
    public function execute(string $accountUuid, int $amount, string $currency): void
    {
        app(LedgerPostingService::class)->post(new PostingRequest(
            reference: "bank_withdrawal:{$this->storedWorkflow->id}:{$this->index}",
            kind: 'withdrawal',
            legs: [new PostingLeg($accountUuid, $currency, -$amount, 'withdrawal', "Bank withdrawal {$currency}")],
        ));
    }
}
