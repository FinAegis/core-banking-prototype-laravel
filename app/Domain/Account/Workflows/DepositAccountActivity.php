<?php

declare(strict_types=1);

namespace App\Domain\Account\Workflows;

use App\Domain\Account\Aggregates\TransactionAggregate;
use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use Workflow\Activity;

/**
 * Credits a USD deposit through LedgerPostingService, so it reaches the
 * account stream, account_balances and the history together. It used to
 * record MoneyAdded, which no projector applies. The reference comes from the
 * workflow and this activity's position in it, so a retry credits once.
 */
class DepositAccountActivity extends Activity
{
    /**
     * The aggregate parameter is no longer used; it stays for the activity
     * signature that stored workflows replay with.
     */
    public function execute(AccountUuid $uuid, Money $money, ?TransactionAggregate $transaction = null): bool
    {
        DirectFundingGuard::assertAllowed($this->storedWorkflow, DepositAccountWorkflow::class);

        app(LedgerPostingService::class)->post(new PostingRequest(
            reference: "account_deposit:{$this->storedWorkflow->id}:{$this->index}",
            kind: 'deposit',
            legs: [new PostingLeg($uuid->getUuid(), 'USD', $money->getAmount(), 'deposit', 'Deposit USD')],
        ));

        return true;
    }
}
