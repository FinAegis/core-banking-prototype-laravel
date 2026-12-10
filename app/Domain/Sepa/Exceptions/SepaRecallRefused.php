<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Exceptions;

/**
 * A recall, or an answer to one, was refused before anything was sent.
 */
final class SepaRecallRefused extends SepaOperatorRefused
{
}
