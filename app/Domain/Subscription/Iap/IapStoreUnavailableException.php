<?php

declare(strict_types=1);

namespace App\Domain\Subscription\Iap;

use RuntimeException;

/**
 * The store could not be asked right now: a dropped connection, a failed
 * sign-in to the store's API, a 5xx or a 429. This says nothing about the
 * purchase, so /iap/verify answers 503 (never stored by the idempotency
 * layer) and the app's retry with the same key runs again.
 *
 * A definite rejection (a store 4xx other than 429, a bad signature, a
 * product we do not sell) is an IapVerificationException instead.
 */
final class IapStoreUnavailableException extends RuntimeException
{
}
