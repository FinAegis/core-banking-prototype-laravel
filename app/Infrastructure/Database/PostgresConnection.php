<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use Illuminate\Database\PostgresConnection as BasePostgresConnection;

/**
 * The connection used for every PostgreSQL database. It differs from the
 * framework's own only in how it looks up a malformed identifier; see
 * {@see PostgresQueryGrammar}.
 */
class PostgresConnection extends BasePostgresConnection
{
    /** @var array<string, string> */
    private array $identifierTypes = [];

    /**
     * The PostgreSQL type of a column (uuid, int8, varchar and so on), or null
     * when the table or the column is not there. A found type is remembered
     * for as long as the connection object lives.
     */
    public function identifierType(string $table, string $column): ?string
    {
        // The name goes to a function that reads it as SQL, so only plain names are asked about.
        if (preg_match('/^[a-z_][a-z0-9_]*(\.[a-z_][a-z0-9_]*)?$/D', $table) !== 1) {
            return null;
        }

        $key = $table . '|' . $column;
        if (isset($this->identifierTypes[$key])) {
            return $this->identifierTypes[$key];
        }

        $type = $this->withoutPretending(fn () => $this->scalar(
            'select t.typname from pg_attribute a join pg_type t on t.oid = a.atttypid '
            . 'where a.attrelid = to_regclass(?) and a.attname = ? and a.attnum > 0 and not a.attisdropped',
            [$table, $column],
        ));

        if (! is_string($type)) {
            return null;
        }

        return $this->identifierTypes[$key] = $type;
    }

    protected function getDefaultQueryGrammar(): PostgresQueryGrammar
    {
        return new PostgresQueryGrammar($this);
    }
}
