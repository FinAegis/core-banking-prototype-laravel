<?php

declare(strict_types=1);

use Tests\TestCase;

uses(TestCase::class);

/**
 * Loads config/database.php as it would be read with these environment values.
 *
 * @param  array<string, string|null>  $values
 * @return array<string, mixed>
 */
function readDatabaseConfigWith(array $values): array
{
    $before = [];

    $set = function (string $name, ?string $value): void {
        if ($value === null) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);

            return;
        }

        $_SERVER[$name] = $_ENV[$name] = $value;
        putenv("{$name}={$value}");
    };

    foreach ($values as $name => $value) {
        $current = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);
        $before[$name] = is_string($current) ? $current : null;
        $set($name, $value);
    }

    try {
        return require base_path('config/database.php');
    } finally {
        foreach ($before as $name => $value) {
            $set($name, $value);
        }
    }
}

it('keeps the tenancy connections on MariaDB by default', function () {
    $config = readDatabaseConfigWith(['DB_CONNECTION' => 'mariadb', 'DB_TENANCY_DRIVER' => null, 'DB_CHARSET' => null, 'DB_PORT' => null]);

    foreach (['central', 'tenant_template', 'tenant'] as $name) {
        expect($config['connections'][$name]['driver'])->toBe('mariadb')
            ->and($config['connections'][$name]['charset'])->toBe('utf8mb4')
            ->and($config['connections'][$name]['port'])->toBe('3306');
    }
});

it('moves the tenancy connections to PostgreSQL with the database', function () {
    $config = readDatabaseConfigWith(['DB_CONNECTION' => 'pgsql', 'DB_TENANCY_DRIVER' => null, 'DB_CHARSET' => null, 'DB_PORT' => null]);

    foreach (['central', 'tenant_template', 'tenant'] as $name) {
        expect($config['connections'][$name]['driver'])->toBe('pgsql')
            ->and($config['connections'][$name]['charset'])->toBe('utf8')
            ->and($config['connections'][$name]['port'])->toBe('5432')
            ->and($config['connections'][$name]['search_path'])->toBe('public');
    }
});

it('lets the tenancy driver be set on its own', function () {
    $config = readDatabaseConfigWith(['DB_CONNECTION' => 'mariadb', 'DB_TENANCY_DRIVER' => 'mysql', 'DB_CHARSET' => null, 'DB_PORT' => null]);

    expect($config['connections']['central']['driver'])->toBe('mysql');
});

it('treats an empty tenancy driver as not set', function (string $connection, string $expected) {
    $config = readDatabaseConfigWith(['DB_CONNECTION' => $connection, 'DB_TENANCY_DRIVER' => '', 'DB_CHARSET' => null, 'DB_PORT' => null]);

    expect($config['connections']['central']['driver'])->toBe($expected);
})->with([
    ['mariadb', 'mariadb'],
    ['mysql', 'mariadb'],
    ['pgsql', 'pgsql'],
]);
