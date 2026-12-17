<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Providers;

/**
 * What a user submits to become a cardholder: name, contact details, country
 * and nationality, and the identity-check questionnaire the provider needs
 * before it issues a card. The card issuer takes the date of birth and the
 * address from the identity check itself (Lepo, 2026-12-16), so they are not
 * asked for.
 */
final readonly class CardholderProfile
{
    public function __construct(
        public string $firstName,
        public string $lastName,
        public string $email,
        public string $phone,
        public string $country,
        public string $nationality,
        public string $occupation,
        public string $annualSalary,
        public string $accountPurpose,
        public string $expectedMonthlyVolume,
        public string $documentIssueDate,
    ) {
    }

    /**
     * The identity-check answers, keyed as the provider names them.
     *
     * @return array<string, string>
     */
    public function questionnaire(): array
    {
        return [
            'occupation'            => $this->occupation,
            'annualSalary'          => $this->annualSalary,
            'accountPurpose'        => $this->accountPurpose,
            'expectedMonthlyVolume' => $this->expectedMonthlyVolume,
            'documentIssueDate'     => $this->documentIssueDate,
        ];
    }
}
