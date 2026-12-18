<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

/**
 * A customer's name, birth date and nationality as their latest completed
 * identity check read them from their document.
 */
final readonly class VerifiedIdentity
{
    public function __construct(
        public string $firstName,
        public string $middleName,
        public string $lastName,
        public ?string $birthDate,
        public ?string $nationality,
    ) {
    }

    /** The full name as screened: first, middle and last name. */
    public function fullName(): string
    {
        return mb_substr(trim(implode(' ', array_filter([$this->firstName, $this->middleName, $this->lastName], static fn (string $part): bool => $part !== ''))), 0, 140);
    }

    /** The name a payee name check shows: first and last name. */
    public function holderName(): string
    {
        return mb_substr($this->firstName . ' ' . $this->lastName, 0, 140);
    }
}
