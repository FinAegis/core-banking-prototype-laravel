<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Activities;

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use Workflow\Activity;

/**
 * Credits an account through LedgerPostingService. The reference comes from
 * the workflow and this activity's position in it, so a retry credits once.
 */
class DepositAssetActivity extends Activity
{
    /**
     * The aggregate parameter is no longer used; it stays for the activity
     * signature that stored workflows replay with.
     */
    public function execute(
        AccountUuid $accountUuid,
        string $assetCode,
        int $amount,
        ?AssetTransactionAggregate $assetTransaction = null
    ): bool {
        app(LedgerPostingService::class)->post(new PostingRequest(
            reference: "wallet_deposit:{$this->storedWorkflow->id}:{$this->index}",
            kind: 'deposit',
            legs: [new PostingLeg((string) $accountUuid, $assetCode, $amount, 'deposit', "Deposit {$assetCode}")],
        ));

        return true;
    }
}
