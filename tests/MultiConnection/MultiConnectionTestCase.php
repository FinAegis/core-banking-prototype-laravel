<?php

declare(strict_types=1);

namespace Tests\MultiConnection;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use Tests\CreatesApplication;
use Tests\MultiConnection\Concerns\RequiresDatabaseServer;
use Tests\MultiConnection\Concerns\TruncatesAllConnections;
use Throwable;

/**
 * Base class for tests that exercise the production multi-session topology.
 *
 * Production runs models with `UsesTenantConnection` on a separate database
 * session from the default connection. The standard `Tests\TestCase` collapses
 * those connections to a single session under APP_ENV=testing — which masks
 * an entire class of multi-session bugs (see PR #960).
 *
 * This base class:
 *   1. Skips the test if no MySQL, MariaDB or PostgreSQL server is reachable
 *      (local dev safety).
 *   2. Sets `database.force_real_tenant_connection = true` so the
 *      UsesTenantConnection trait stops collapsing.
 *   3. Purges both PDO instances so the two connections are independent
 *      database sessions for the lifetime of the test.
 *   4. Truncates non-preserved tables before and after each test (we cannot
 *      use RefreshDatabase — its single-connection transaction is exactly
 *      what we are trying to test against).
 */
abstract class MultiConnectionTestCase extends BaseTestCase
{
    use CreatesApplication;
    use RequiresDatabaseServer;
    use TruncatesAllConnections;

    /** A session of its own, for what another request does at the same time. */
    private const string SECOND_CONNECTION = 'second_request';

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipIfDatabaseServerUnavailable();

        Config::set('database.force_real_tenant_connection', true);
        Config::set('cache.default', 'array');

        DB::purge((string) Config::get('database.default'));
        DB::purge('tenant');

        $this->truncateAllConnections();
    }

    protected function tearDown(): void
    {
        if (Config::get('database.force_real_tenant_connection') === true) {
            // A failing test may leave a transaction open on either connection.
            // Open transactions hold metadata locks that block TRUNCATE for
            // 10s+, cascading the failure into every subsequent test's setUp.
            $this->rollBackOpenTransactions();
            $this->truncateAllConnections();
        }

        parent::tearDown();
    }

    /**
     * Runs $write as another request would: in a separate session that commits
     * by itself. Every model and query in $write uses that session.
     *
     * A lock that the test already holds makes $write wait. It then fails after
     * $lockWaitSeconds with a lock timeout, which wasLockTimeout() recognises.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    protected function asAnotherRequest(Closure $write, int $lockWaitSeconds = 2): mixed
    {
        $default = (string) Config::get('database.default');
        $tenant = Config::get('database.connections.tenant');
        $first = [$default => DB::connection($default), 'tenant' => DB::connection('tenant')];

        Config::set('database.connections.' . self::SECOND_CONNECTION, Config::get("database.connections.{$default}"));
        $second = DB::connection(self::SECOND_CONNECTION);
        $this->setLockWait($second, $lockWaitSeconds);

        $open = new ReflectionProperty(DatabaseManager::class, 'connections');
        $use = function (array $connections) use ($open): void {
            $manager = DB::getFacadeRoot();
            $open->setValue($manager, array_merge($open->getValue($manager), $connections));
        };

        $use([$default => $second, 'tenant' => $second]);

        try {
            return $write();
        } finally {
            $use($first);
            Config::set('database.connections.tenant', $tenant);
            DB::purge(self::SECOND_CONNECTION);
        }
    }

    /**
     * Lets another request do the same thing at the same moment. Returns the
     * lock timeout when this request made it wait, or null when it went
     * through. Any other error is thrown.
     *
     * @param  Closure(): mixed  $sameThing
     */
    protected function competeWith(Closure $sameThing): ?Throwable
    {
        try {
            $this->asAnotherRequest($sameThing, 1);

            return null;
        } catch (Throwable $e) {
            if ($e instanceof LockTimeoutException || $this->wasLockTimeout($e)) {
                return $e;
            }

            throw $e;
        }
    }

    protected function setLockWait(Connection $connection, int $seconds): void
    {
        $connection->statement($connection->getDriverName() === 'pgsql'
            ? "set lock_timeout = '{$seconds}s'"
            : "set innodb_lock_wait_timeout = {$seconds}");
    }

    /** True when a statement gave up waiting for a row that another session holds. */
    protected function wasLockTimeout(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if (str_contains($cause->getMessage(), 'Lock wait timeout') || str_contains($cause->getMessage(), '55P03')) {
                return true;
            }
        }

        return false;
    }

    private function rollBackOpenTransactions(): void
    {
        foreach ([(string) Config::get('database.default'), 'tenant'] as $connection) {
            while (DB::connection($connection)->transactionLevel() > 0) {
                DB::connection($connection)->rollBack();
            }
        }
    }
}
