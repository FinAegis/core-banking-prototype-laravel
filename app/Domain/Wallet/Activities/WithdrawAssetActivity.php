<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Activities;

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\Exceptions\NotEnoughFunds;
use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use Workflow\Activity;

/**
 * Debits an account through LedgerPostingService; the account's stream
 * decides whether it holds the amount. The reference comes from the workflow
 * and this activity's position in it, so a retry debits once.
 */
class WithdrawAssetActivity extends Activity
{
    /**
     * The aggregate parameter is no longer used; it stays for the activity
     * signature that stored workflows replay with.
     *
     * @throws NotEnoughFunds
     */
    public function execute(
        AccountUuid $accountUuid,
        string $assetCode,
        int $amount,
        ?AssetTransactionAggregate $assetTransaction = null
    ): bool {
        try {
            app(LedgerPostingService::class)->post(new PostingRequest(
                reference: "wallet_withdraw:{$this->storedWorkflow->id}:{$this->index}",
                kind: 'withdrawal',
                legs: [new PostingLeg((string) $accountUuid, $assetCode, -$amount, 'withdrawal', "Withdrawal {$assetCode}")],
            ));
        } catch (InsufficientFunds $short) {
            throw new NotEnoughFunds($short->getMessage(), 0, $short);
        }

        return true;
    }
}
