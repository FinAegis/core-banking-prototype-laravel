<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Asset and basket codes of 50 characters, on PostgreSQL.
 *
 * MySQL and MariaDB got the width from the two 2025_08_14 migrations. Only the
 * width is copied: the columns stay required and the foreign keys keep their
 * delete rules. Nothing runs on any other database.
 */
return new class () extends Migration {
    /** Columns that hold an asset code but may have no foreign key. */
    private const WITHOUT_KEY = [
        ['basket_components', 'asset_code'],
        ['exchange_orders', 'base_asset_code'],
        ['exchange_orders', 'quote_asset_code'],
        ['exchange_trades', 'base_asset_code'],
        ['exchange_trades', 'quote_asset_code'],
        ['exchange_rates', 'from_asset_code'],
        ['exchange_rates', 'to_asset_code'],
    ];

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $columns = [['assets', 'code'], ['basket_assets', 'code']];

        $keys = DB::select(<<<'SQL'
            SELECT child.relname AS table_name, attribute.attname AS column_name
            FROM pg_constraint AS key
            JOIN pg_class AS child ON child.oid = key.conrelid
            JOIN pg_class AS parent ON parent.oid = key.confrelid
            JOIN pg_attribute AS attribute ON attribute.attrelid = key.conrelid AND attribute.attnum = key.conkey[1]
            JOIN pg_attribute AS target ON target.attrelid = key.confrelid AND target.attnum = key.confkey[1]
            WHERE key.contype = 'f'
              AND key.connamespace = current_schema()::regnamespace
              AND parent.relname IN ('assets', 'basket_assets')
              AND target.attname = 'code'
            SQL);

        foreach ($keys as $key) {
            $columns[] = [$key->table_name, $key->column_name];
        }

        foreach (self::WITHOUT_KEY as [$table, $column]) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                $columns[] = [$table, $column];
            }
        }

        foreach (array_unique($columns, SORT_REGULAR) as [$table, $column]) {
            DB::statement("ALTER TABLE \"{$table}\" ALTER COLUMN \"{$column}\" TYPE varchar(50)");
        }
    }

    public function down(): void
    {
        // Narrowing the columns again could cut stored codes.
    }
};
