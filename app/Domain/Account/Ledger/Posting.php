<?php

declare(strict_types=1);

namespace App\Domain\Account\Ledger;

use App\Domain\Account\Ledger\Models\LedgerPosting;

/**
 * A booked posting. alreadyPosted is true when the reference had been booked
 * before this call, so this call moved no money.
 */
final readonly class Posting
{
    public function __construct(
        public string $uuid,
        public string $reference,
        public string $kind,
        public bool $alreadyPosted,
    ) {
    }

    public static function fromModel(LedgerPosting $posting, bool $alreadyPosted): self
    {
        return new self($posting->uuid, $posting->reference, $posting->kind, $alreadyPosted);
    }
}
