<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Activities;

use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\Exceptions\NotEnoughFunds;
use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use Workflow\Activity;

/**
 * Moves an asset between two accounts in one posting: the debit and the
 * credit commit together, so a transfer can no longer debit the sender and
 * then fail to credit the recipient. The reference comes from the workflow
 * and this activity's position in it, so a retry moves the money once. The
 * transfer uuid is the identifier the caller already gave to the user.
 */
class TransferAssetActivity extends Activity
{
    /**
     * @throws NotEnoughFunds
     */
    public function execute(
        AccountUuid $fromAccountUuid,
        AccountUuid $toAccountUuid,
        string $assetCode,
        int $amount,
        ?string $reference = null,
        ?string $transferUuid = null
    ): bool {
        $from = (string) $fromAccountUuid;
        $to = (string) $toAccountUuid;

        try {
            app(LedgerPostingService::class)->post(new PostingRequest(
                reference: "wallet_transfer:{$this->storedWorkflow->id}:{$this->index}",
                kind: 'transfer',
                legs: [
                    new PostingLeg($from, $assetCode, -$amount, 'transfer_out', 'Transfer to ' . substr($to, 0, 8), $to),
                    new PostingLeg($to, $assetCode, $amount, 'transfer_in', 'Transfer from ' . substr($from, 0, 8), $from),
                ],
                metadata: $reference === null || $reference === '' ? [] : ['client_reference' => $reference],
                uuid: $transferUuid,
            ));
        } catch (InsufficientFunds $short) {
            throw new NotEnoughFunds($short->getMessage(), 0, $short);
        }

        return true;
    }
}
