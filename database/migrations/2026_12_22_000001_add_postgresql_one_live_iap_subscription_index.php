<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One live store subscription per user, on PostgreSQL.
 *
 * MySQL and MariaDB get this rule from the generated column in
 * 2026_05_10_180001_create_iap_subscriptions_table. PostgreSQL says it with a
 * partial unique index. Nothing runs on any other database.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(
            'CREATE UNIQUE INDEX iap_subscriptions_one_live_per_user ON iap_subscriptions (user_id) '
            . "WHERE status IN ('active', 'trialing', 'past_due', 'grace_period', 'paused')"
        );
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS iap_subscriptions_one_live_per_user');
    }
};
