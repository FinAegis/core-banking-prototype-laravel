<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Operations;

/**
 * One operations check: what was checked, its state, and a sentence that
 * says what the operator sees. The detail never holds addresses, emails or
 * secrets, because the health endpoint returns it.
 */
final readonly class OperationsCheck
{
    public function __construct(
        public string $key,
        public string $label,
        public CheckStatus $status,
        public string $detail,
    ) {
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string}
     */
    public function toArray(): array
    {
        return [
            'key'    => $this->key,
            'label'  => $this->label,
            'status' => $this->status->value,
            'detail' => $this->detail,
        ];
    }
}
