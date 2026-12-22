<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;

/**
 * Runs a statement whose database error the caller catches and carries on from.
 *
 * On PostgreSQL an error breaks the whole open transaction, and every later
 * statement fails. A savepoint limits the damage to this one statement. MySQL,
 * MariaDB and SQLite undo only the failed statement by themselves, so there
 * the statement runs as it is.
 *
 * Use forModel() with the model that is written: models with
 * UsesTenantConnection have a connection of their own.
 */
final class Savepoint
{
    /**
     * Runs the statement on the connection that the model uses.
     *
     * @template T
     *
     * @param  Model|class-string<Model>  $model
     * @param  Closure(): T  $statement
     * @return T
     */
    public static function forModel(Model|string $model, Closure $statement): mixed
    {
        return self::run((is_string($model) ? new $model() : $model)->getConnection(), $statement);
    }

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
