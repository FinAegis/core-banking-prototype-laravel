<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use Closure;
use PHPUnit\Framework\AssertionFailedError;

/**
 * Runs a call that must be refused and returns the error code it was refused
 * with, so a test can compare it.
 */
final class RefusalCode
{
    public static function of(Closure $call): string
    {
        try {
            $call();
        } catch (SepaPaymentRefused $e) {
            return $e->errorCode;
        }

        throw new AssertionFailedError('Expected the call to be refused with SepaPaymentRefused.');
    }
}
