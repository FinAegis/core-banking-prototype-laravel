<?php

declare(strict_types=1);

namespace App\Domain\Asset\Workflows\Activities;

use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Workflows\DirectFundingGuard;
use App\Domain\Asset\Services\AssetTransactionBooking;
use App\Domain\Asset\Workflows\AssetDepositWorkflow;
use Workflow\Activity;

class DepositAssetActivity extends Activity
{
    /**
     * Execute asset deposit activity.
     */
    public function execute(
        AccountUuid $accountUuid,
        string $assetCode,
        Money $money,
        ?string $description = null
    ): string {
        DirectFundingGuard::assertAllowed($this->storedWorkflow, AssetDepositWorkflow::class);

        // The same id for every attempt at this step, so a retry credits once.
        $transactionId = AssetTransactionBooking::idFor("asset_deposit:{$this->storedWorkflow->id}:{$this->index}");

        app(AssetTransactionBooking::class)->deposit(
            transactionId: $transactionId,
            accountUuid: (string) $accountUuid,
            assetCode: $assetCode,
            amount: $money->getAmount(),
            description: $description ?: "Asset deposit: {$assetCode}",
            metadata: [
                'workflow' => 'AssetDepositWorkflow',
                'activity' => 'DepositAssetActivity',
            ],
        );

        return $transactionId;
    }
}
