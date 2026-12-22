<?php

declare(strict_types=1);

namespace App\Infrastructure\Database\SchemaParity;

use InvalidArgumentException;

/**
 * Takes the accepted differences out of a schema comparison.
 */
final class ParityAllowlist
{
    /**
     * @param  list<string>  $differences
     * @param  array<string, string>  $allowlist  an exact difference line => why it is accepted
     * @return array{unexplained: list<string>, unused: list<string>}
     */
    public static function apply(array $differences, array $allowlist): array
    {
        foreach ($allowlist as $line => $reason) {
            if (trim($reason) === '') {
                throw new InvalidArgumentException("The accepted difference \"{$line}\" has no reason.");
            }
        }

        $accepted = array_keys($allowlist);

        return [
            'unexplained' => array_values(array_diff($differences, $accepted)),
            'unused'      => array_values(array_diff($accepted, $differences)),
        ];
    }
}
