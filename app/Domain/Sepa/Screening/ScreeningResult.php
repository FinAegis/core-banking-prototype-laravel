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
    ) {
    }

    public static function clear(): self
    {
        return new self(self::CLEAR);
    }

    public static function hit(string $listName, string $matchedName): self
    {
        return new self(self::HIT, $listName, $matchedName);
    }

    public static function unavailable(): self
    {
        return new self(self::UNAVAILABLE);
    }
}
