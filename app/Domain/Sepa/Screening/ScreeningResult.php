<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

final readonly class ScreeningResult
{
    public const string CLEAR = 'clear';

    public const string HIT = 'hit';

    public const string UNAVAILABLE = 'unavailable';

    private function __construct(
        public string $outcome,
        public ?string $listName = null,
        public ?string $matchedName = null,
        // Which list entry hit ("eu:{logicalId}", "simulated:{name}"), the
        // key an operator's clearance is stored under.
        public ?string $entityKey = null,
        // What hit: the party's name ("name") or the payment purpose text
        // ("remittance").
        public ?string $via = null,
    ) {
    }

    public static function clear(): self
    {
        return new self(self::CLEAR);
    }

    public static function hit(string $listName, string $matchedName, ?string $entityKey = null, string $via = 'name'): self
    {
        return new self(self::HIT, $listName, $matchedName, $entityKey, $via);
    }

    public static function unavailable(): self
    {
        return new self(self::UNAVAILABLE);
    }
}
