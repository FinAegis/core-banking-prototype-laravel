<?php

declare(strict_types=1);

namespace App\Domain\Account\Ledger;

/**
 * One account and asset of a posting. The delta is signed, in the asset's
 * minor units: positive credits the account, negative debits it.
 * historyType is the history row's type: deposit, withdrawal, transfer_in,
 * transfer_out, or align (no history row).
 */
final readonly class PostingLeg
{
    public function __construct(
        public string $accountUuid,
        public string $assetCode,
        public int $delta,
        public string $historyType,
        public string $description,
        public ?string $relatedAccountUuid = null,
        public ?string $subtype = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'account_uuid'         => $this->accountUuid,
            'asset_code'           => $this->assetCode,
            'delta'                => $this->delta,
            'history_type'         => $this->historyType,
            'description'          => $this->description,
            'related_account_uuid' => $this->relatedAccountUuid,
            'subtype'              => $this->subtype,
        ];
    }
}
