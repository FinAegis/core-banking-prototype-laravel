<?php

namespace App\Domain\Wallet\Workflows;

use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Wallet\Activities\TransferAssetActivity;
use Generator;
use Workflow\ActivityStub;
use Workflow\Workflow;

class WalletTransferWorkflow extends Workflow
{
    /**
     * Transfer an asset between accounts in one posting (TransferAssetActivity):
     * the debit and the credit commit together, so there is nothing to
     * compensate. A short balance fails the activity with NotEnoughFunds.
     */
    public function execute(
        AccountUuid $fromAccountUuid,
        AccountUuid $toAccountUuid,
        string $assetCode,
        int $amount,
        ?string $reference = null,
        ?string $transferUuid = null
    ): Generator {
        return yield ActivityStub::make(
            TransferAssetActivity::class,
            $fromAccountUuid,
            $toAccountUuid,
            $assetCode,
            $amount,
            $reference,
            $transferUuid
        );
    }
}
