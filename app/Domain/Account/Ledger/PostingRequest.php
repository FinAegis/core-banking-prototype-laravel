<?php

declare(strict_types=1);

namespace App\Domain\Account\Ledger;

/**
 * A balance change to book once. The reference is the caller's idempotency
 * key (at most 100 characters), the same for every attempt at the same
 * operation, for example "asset_transfer:{transferId}".
 *
 * The uuid is the identifier the posting gets, for a caller that has already
 * told somebody how to find it. Without one the ledger makes it.
 */
final readonly class PostingRequest
{
    public const array KINDS = ['deposit', 'withdrawal', 'transfer', 'conversion', 'align'];

    /**
     * @param  list<PostingLeg>  $legs
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $reference,
        public string $kind,
        public array $legs,
        public array $metadata = [],
        public ?string $uuid = null,
    ) {
    }

    /**
     * The same for the same kind and legs in any order, so a reused reference
     * with different money can be told apart from a retry.
     */
    public function fingerprint(): string
    {
        $legs = array_map(
            fn (PostingLeg $leg): string => "{$leg->accountUuid}|{$leg->assetCode}|{$leg->delta}",
            $this->legs
        );
        sort($legs);

        return hash('sha256', $this->kind . "\n" . implode("\n", $legs));
    }
}
