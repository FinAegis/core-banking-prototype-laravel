<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Concerns;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Throwable;

trait RequiresDatabaseServer
{
    /**
     * Skip the test when the default database is not a reachable MySQL,
     * MariaDB or PostgreSQL server.
     *
     * Multi-connection tests assert how row locks behave between independent
     * sessions, which an in-memory SQLite does not have. On dev machines
     * without a server the tests skip, so `pest --parallel` stays green. CI is
     * the source of truth.
     */
    protected function skipIfDatabaseServerUnavailable(): void
    {
        if (! Config::has('database.connections.tenant')) {
            $this->markTestSkipped('Multi-connection tests require a "tenant" connection in database config.');
        }

        $driver = Config::get('database.connections.' . Config::get('database.default') . '.driver');

        if (! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            $this->markTestSkipped(
                "Multi-connection tests require MySQL, MariaDB or PostgreSQL; default driver is '{$driver}'."
            );
        }

        try {
            DB::connection()->getPdo();
        } catch (Throwable $e) {
            $this->markTestSkipped('Database server not reachable: ' . $e->getMessage());
        }
    }
}
