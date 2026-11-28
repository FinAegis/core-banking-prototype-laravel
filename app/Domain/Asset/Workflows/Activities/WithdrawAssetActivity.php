<?php

declare(strict_types=1);

namespace App\Domain\Asset\Workflows\Activities;

use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Asset\Services\AssetTransactionBooking;
use Workflow\Activity;

class WithdrawAssetActivity extends Activity
{
    /**
     * Execute asset withdrawal activity.
     */
    public function execute(
        AccountUuid $accountUuid,
        string $assetCode,
        Money $money,
        ?string $description = null
    ): string {
        // The same id for every attempt at this step, so a retry debits once.
        // The account's stream decides whether it holds the amount: a short
        // withdrawal throws InsufficientFunds (non-retryable) and moves nothing.
        $transactionId = AssetTransactionBooking::idFor("asset_withdraw:{$this->storedWorkflow->id}:{$this->index}");

        app(AssetTransactionBooking::class)->withdraw(
            transactionId: $transactionId,
            accountUuid: (string) $accountUuid,
            assetCode: $assetCode,
            amount: $money->getAmount(),
            description: $description ?: "Asset withdrawal: {$assetCode}",
            metadata: [
                'workflow' => 'AssetWithdrawWorkflow',
                'activity' => 'WithdrawAssetActivity',
            ],
        );

        return $transactionId;
    }
}
