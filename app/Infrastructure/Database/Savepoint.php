<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use Closure;
use Illuminate\Database\Connection;

/**
 * Runs a statement whose database error the caller catches and carries on from.
 *
 * On PostgreSQL an error breaks the whole open transaction, and every later
 * statement fails. A savepoint limits the damage to this one statement. MySQL,
 * MariaDB and SQLite undo only the failed statement by themselves, so there
 * the statement runs as it is.
 *
 * Pass the connection of the model that is written. Models with
 * UsesTenantConnection have a connection of their own.
 */
final class Savepoint
{
    /**
     * @template T
     *
     * @param  Closure(): T  $statement
     * @return T
     */
    public static function run(Connection $connection, Closure $statement): mixed
    {
        if ($connection->getDriverName() !== 'pgsql' || $connection->transactionLevel() === 0) {
            return $statement();
        }

        return $connection->transaction($statement);
    }
}
