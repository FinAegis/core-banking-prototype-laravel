<?php

declare(strict_types=1);

namespace App\Infrastructure\Database\SchemaParity;

use RuntimeException;

/**
 * The comparison cannot be made. The message is shown to the operator, so it never holds a database URL.
 */
final class SchemaParityException extends RuntimeException
{
}
