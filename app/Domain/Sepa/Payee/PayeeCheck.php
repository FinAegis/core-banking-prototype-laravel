<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Payee;

final readonly class PayeeCheck
{
    public function __construct(
        public PayeeMatch $result,
        public ?string $suggestedName = null,
    ) {
    }

    /** @return array{result: string, suggested_name: string|null} */
    public function toArray(): array
    {
        return ['result' => $this->result->value, 'suggested_name' => $this->suggestedName];
    }
}
