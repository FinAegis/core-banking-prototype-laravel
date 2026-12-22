<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Support\Str;
use Stringable;

/**
 * PostgreSQL refuses to compare an identifier column with a value that is not
 * an identifier, and the refusal breaks the open transaction. MySQL and
 * MariaDB find nothing. This grammar makes PostgreSQL find nothing too.
 *
 * Conditions with a real identifier or a number are compiled exactly as the
 * framework compiles them, so they keep using their indexes.
 */
class PostgresQueryGrammar extends PostgresGrammar
{
    /** The biggest value of each whole number type. */
    private const MAX_INTEGER = ['int2' => '32767', 'int4' => '2147483647', 'int8' => '9223372036854775807'];

    /**
     * @param  array<string, mixed>  $where
     */
    protected function whereBasic(Builder $query, $where): string
    {
        $operator = $where['operator'];

        if (in_array($operator, ['=', '!=', '<>'], true) && $this->isMalformed($query, $where['column'], $where['value'])) {
            // The value is never null, so the first form is false for every row
            // and needs no scan of the table. It still uses its binding.
            return $operator === '=' && $this->typeOf($query, $where['column']) !== null
                ? '(' . $this->parameter($where['value']) . '::text is null)'
                : $this->wrap($where['column']) . '::text ' . $operator . ' ' . $this->parameter($where['value']);
        }

        return parent::whereBasic($query, $where);
    }

    /**
     * @param  array<string, mixed>  $where
     */
    protected function whereIn(Builder $query, $where): string
    {
        return $this->listAsText($query, $where, 'in') ?? parent::whereIn($query, $where);
    }

    /**
     * @param  array<string, mixed>  $where
     */
    protected function whereNotIn(Builder $query, $where): string
    {
        return $this->listAsText($query, $where, 'not in') ?? parent::whereNotIn($query, $where);
    }

    /**
     * @param  array<string, mixed>  $where
     */
    private function listAsText(Builder $query, array $where, string $operator): ?string
    {
        foreach ($where['values'] as $value) {
            if ($this->isMalformed($query, $where['column'], $value)) {
                return $this->wrap($where['column']) . '::text ' . $operator . ' (' . $this->parameterize($where['values']) . ')';
            }
        }

        return null;
    }

    /**
     * Whether PostgreSQL would refuse to compare the column with the value.
     */
    private function isMalformed(Builder $query, mixed $column, mixed $value): bool
    {
        if (! is_string($column) || preg_match('/(^|[._])(uuid|id)$/D', $column) !== 1) {
            return false;
        }

        if ($value instanceof Stringable && ! $value instanceof Expression) {
            $value = (string) $value;
        }

        if (! is_string($value) || Str::isUuid($value)) {
            return false;
        }

        $type = $this->typeOf($query, $column);

        return match (true) {
            $type === 'uuid'                => true,
            isset(self::MAX_INTEGER[$type]) => ! ctype_digit($value) || bccomp($value, self::MAX_INTEGER[$type]) > 0,
            $type === null                  => ! ctype_digit($value),
            default                         => false,
        };
    }

    private function typeOf(Builder $query, string $column): ?string
    {
        if (! $this->connection instanceof PostgresConnection) {
            return null;
        }

        $dot = strrpos($column, '.');
        $owner = $dot === false ? null : substr($column, 0, $dot);
        $table = $owner === null ? $query->from : $this->tableNamed($query, $owner);

        if (! is_string($table)) {
            return null;
        }

        return $this->connection->identifierType(
            $this->connection->getTablePrefix() . self::splitAlias($table)[0],
            $dot === false ? $column : substr($column, $dot + 1),
        );
    }

    /**
     * The table behind a name used in the query, which may be a short name.
     */
    private function tableNamed(Builder $query, string $name): string
    {
        $tables = [$query->from, ...array_map(fn ($join) => $join->table, $query->joins ?? [])];

        foreach ($tables as $table) {
            if (is_string($table) && self::splitAlias($table)[1] === $name) {
                return $table;
            }
        }

        return $name;
    }

    /**
     * @return array{string, string} the table and the name the query uses for it
     */
    private static function splitAlias(string $table): array
    {
        $parts = preg_split('/\s+as\s+/i', $table) ?: [$table];

        return [$parts[0], $parts[1] ?? $parts[0]];
    }
}
