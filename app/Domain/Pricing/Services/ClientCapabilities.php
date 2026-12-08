<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use Illuminate\Http\Request;

/**
 * What the app build says it can do, from the X-Client-Capabilities header:
 * a comma-separated list such as "topup_fee_v1". The app version alone is
 * not enough, because every build reports the same version. The server
 * never adds a fee for a build that did not name it here.
 */
final class ClientCapabilities
{
    public const HEADER = 'X-Client-Capabilities';

    public const TOPUP_FEE_V1 = 'topup_fee_v1';

    private const MAX_ENTRIES = 20;

    private const MAX_LENGTH = 40;

    /**
     * @param  list<string>  $values
     */
    private function __construct(private readonly array $values)
    {
    }

    public static function fromRequest(Request $request): self
    {
        $raw = (string) $request->header(self::HEADER, '');
        $parts = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $part): bool => $part !== ''));

        // An overlong header is ignored as a whole, so nothing is read from it.
        if (count($parts) > self::MAX_ENTRIES) {
            return new self([]);
        }

        return new self(array_values(array_filter($parts, static fn (string $part): bool => strlen($part) <= self::MAX_LENGTH)));
    }

    public function has(string $capability): bool
    {
        return in_array($capability, $this->values, true);
    }
}
