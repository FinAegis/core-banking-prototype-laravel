<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The few SQL expressions that have no form common to every database.
 *
 * Everything else in `app/` is written with the query builder or in standard
 * SQL; tests/Unit/Architecture/PortableSqlTest.php checks that. The names of
 * columns and JSON keys given here are fixed text in the code. A value from a
 * request is always bound.
 */
final class Sql
{
    /**
     * Whole seconds from one moment to another. Negative when the end is
     * earlier, null when one of them is not known.
     */
    public static function secondsBetween(string $from, string $to, ?Connection $connection = null): string
    {
        $connection ??= DB::connection();
        $from = self::column($from, $connection);
        $to = self::column($to, $connection);

        return match (self::driver($connection)) {
            'mysql'  => "TIMESTAMPDIFF(SECOND, {$from}, {$to})",
            'pgsql'  => "CAST(TRUNC(EXTRACT(EPOCH FROM ({$to} - {$from}))) AS bigint)",
            'sqlite' => '((' . self::sqliteMilliseconds($to) . ' - ' . self::sqliteMilliseconds($from) . ') / 1000)',
        };
    }

    /**
     * The period a moment belongs to, as text that sorts by time.
     *
     * @param  string  $unit  minute (2026-12-22 14:05), hour (2026-12-22 14:00),
     *                        day (2026-12-22), week (the date of its Monday) or month (2026-12)
     */
    public static function period(string $column, string $unit, ?Connection $connection = null): string
    {
        $connection ??= DB::connection();
        $column = self::column($column, $connection);
        $driver = self::driver($connection);

        if ($unit === 'week') {
            return match ($driver) {
                'mysql'  => "DATE_FORMAT(DATE_SUB({$column}, INTERVAL WEEKDAY({$column}) DAY), '%Y-%m-%d')",
                'pgsql'  => "to_char(date_trunc('week', {$column}), 'YYYY-MM-DD')",
                'sqlite' => "date({$column}, '-6 days', 'weekday 1')",
            };
        }

        [$mysql, $pgsql, $sqlite] = match ($unit) {
            'minute' => ['%Y-%m-%d %H:%i', 'YYYY-MM-DD HH24:MI', '%Y-%m-%d %H:%M'],
            'hour'   => ['%Y-%m-%d %H:00', 'YYYY-MM-DD HH24:00', '%Y-%m-%d %H:00'],
            'day'    => ['%Y-%m-%d', 'YYYY-MM-DD', '%Y-%m-%d'],
            'month'  => ['%Y-%m', 'YYYY-MM', '%Y-%m'],
            default  => throw new InvalidArgumentException("Unknown period: {$unit}"),
        };

        return match ($driver) {
            'mysql'  => "DATE_FORMAT({$column}, '{$mysql}')",
            'pgsql'  => "to_char({$column}, '{$pgsql}')",
            'sqlite' => "strftime('{$sqlite}', {$column})",
        };
    }

    /**
     * A number inside a JSON column. Null when the key is missing or holds
     * null, and 0 when it holds a text that is not a number.
     *
     * @param  string  $path  the keys from the outside in, such as summary.total_amount
     */
    public static function jsonNumber(string $column, string $path, ?Connection $connection = null): string
    {
        if (preg_match('/^\w+(\.\w+)*$/', $path) !== 1) {
            throw new InvalidArgumentException("Not a JSON path: {$path}");
        }

        $connection ??= DB::connection();
        $column = self::column($column, $connection);

        switch (self::driver($connection)) {
            case 'mysql':
                return "CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.{$path}')), 'null') AS DECIMAL(40, 10))";
            case 'pgsql':
                $text = "({$column} #>> '{" . str_replace('.', ',', $path) . "}')";

                // No question marks in the pattern: PDO would take one for a binding.
                return "(CASE WHEN {$text} ~ '^[+-]{0,1}[0-9]+([.][0-9]+){0,1}([eE][+-]{0,1}[0-9]+){0,1}$'"
                    . " THEN CAST({$text} AS numeric) WHEN {$text} IS NOT NULL THEN 0 END)";
            default:
                return "CAST(json_extract({$column}, '$.{$path}') AS NUMERIC)";
        }
    }

    /**
     * True for a JSON column that holds an empty list or an empty object.
     */
    public static function jsonIsEmpty(string $column, ?Connection $connection = null): string
    {
        $connection ??= DB::connection();
        $column = self::column($column, $connection);

        return match (self::driver($connection)) {
            'mysql'  => "JSON_LENGTH({$column}) = 0",
            'pgsql'  => "CAST({$column} AS jsonb) IN ('[]'::jsonb, '{}'::jsonb)",
            'sqlite' => "json({$column}) IN ('[]', '{}')",
        };
    }

    /**
     * How many connections the database server has open, or null when the
     * database has no such number.
     */
    public static function openConnections(?Connection $connection = null): ?int
    {
        $connection ??= DB::connection();

        return match (self::driver($connection)) {
            'mysql'  => (int) $connection->selectOne("SHOW STATUS LIKE 'Threads_connected'")->Value,
            'pgsql'  => (int) $connection->scalar('SELECT SUM(numbackends) FROM pg_stat_database'),
            'sqlite' => null,
        };
    }

    private static function sqliteMilliseconds(string $column): string
    {
        return "(CAST(strftime('%s', {$column}) AS INTEGER) * 1000 + CAST(substr(strftime('%f', {$column}), 4) AS INTEGER))";
    }

    /**
     * @return 'mysql'|'pgsql'|'sqlite'
     */
    private static function driver(Connection $connection): string
    {
        return match ($driver = $connection->getDriverName()) {
            'mysql', 'mariadb' => 'mysql',
            'pgsql', 'sqlite'  => $driver,
            default            => throw new InvalidArgumentException("No SQL for the database driver {$driver}"),
        };
    }

    private static function column(string $column, Connection $connection): string
    {
        if (preg_match('/^\w+(\.\w+)?$/', $column) !== 1) {
            throw new InvalidArgumentException("Not a column name: {$column}");
        }

        return $connection->getQueryGrammar()->wrap($column);
    }
}
