<?php

declare(strict_types=1);

namespace Zelta\Exceptions;

/**
 * Thrown when a 402 asks for a payment outside the configured policy
 * (above the ceiling, on a network or to a recipient that is not allowed,
 * or for a protocol without a ceiling). Nothing was signed or paid.
 */
class PaymentPolicyViolationException extends PaymentRequiredException
{
    /**
     * @param array<string, mixed> $requirements
     */
    public function __construct(
        string $url,
        public readonly string $reason,
        public readonly string $amount,
        public readonly string $network,
        public readonly string $payTo,
        array $requirements = [],
        public readonly string $asset = '',
    ) {
        parent::__construct($url, $requirements);
        $this->message = "Payment for {$url} refused by the payment policy ({$reason}): amount {$amount} {$asset} on {$network} to {$payTo}.";
    }
}
