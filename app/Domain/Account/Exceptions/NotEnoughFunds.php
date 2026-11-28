<?php

namespace App\Domain\Account\Exceptions;

use DomainException;
use Workflow\Exceptions\NonRetryableExceptionContract;

/**
 * The account does not hold enough of the asset. Retrying cannot change
 * that, so a workflow activity that throws it fails at once.
 */
class NotEnoughFunds extends DomainException implements NonRetryableExceptionContract
{
}
