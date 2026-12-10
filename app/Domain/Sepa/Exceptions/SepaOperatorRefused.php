<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Exceptions;

use RuntimeException;

/**
 * An operator action was refused before anything changed. The message is
 * plain and may be shown to the operator.
 */
class SepaOperatorRefused extends RuntimeException
{
}
