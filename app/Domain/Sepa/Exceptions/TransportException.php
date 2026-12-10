<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Exceptions;

use RuntimeException;

/**
 * A message could not be handed to the payment system. When notSent() is
 * true it surely never left, so the payment can be undone. Otherwise the
 * outcome is unknown and the payment waits for the system's status.
 */
final class TransportException extends RuntimeException
{
    private function __construct(string $message, private readonly bool $notSent)
    {
        parent::__construct($message);
    }

    public static function notSentBecause(string $reason): self
    {
        return new self($reason, true);
    }

    public static function outcomeUnknown(string $reason): self
    {
        return new self($reason, false);
    }

    public function notSent(): bool
    {
        return $this->notSent;
    }
}
