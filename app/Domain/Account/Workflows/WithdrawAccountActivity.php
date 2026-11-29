<?php

declare(strict_types=1);

namespace App\Domain\Account\Workflows;

use App\Domain\Account\Aggregates\TransactionAggregate;
use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Exceptions\NotEnoughFunds;
use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use Workflow\Activity;

/**
 * Debits a USD withdrawal through LedgerPostingService; the account stream
 * decides whether it holds the amount. It used to record MoneySubtracted,
 * which no projector applies. The reference comes from the workflow and this
 * activity's position in it, so a retry debits once.
 */
class WithdrawAccountActivity extends Activity
{
    /**
     * The aggregate parameter is no longer used; it stays for the activity
     * signature that stored workflows replay with.
     *
     * @throws NotEnoughFunds
     */
    public function execute(AccountUuid $uuid, Money $money, ?TransactionAggregate $transaction = null): bool
    {
        try {
            app(LedgerPostingService::class)->post(new PostingRequest(
                reference: "account_withdraw:{$this->storedWorkflow->id}:{$this->index}",
                kind: 'withdrawal',
                legs: [new PostingLeg($uuid->getUuid(), 'USD', -$money->getAmount(), 'withdrawal', 'Withdrawal USD')],
            ));
        } catch (InsufficientFunds $short) {
            throw new NotEnoughFunds($short->getMessage(), 0, $short);
        }

        return true;
    }
}
