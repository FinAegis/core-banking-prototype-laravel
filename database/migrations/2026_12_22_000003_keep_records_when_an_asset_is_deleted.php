<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An asset that has records can no longer be deleted, on MySQL and MariaDB.
 *
 * The migration of 2025-08-14 that widened the asset codes made the foreign
 * keys delete the settlements, custodian transfers, exchange rates and basket
 * parts together with the asset. The original keys refused the deletion, and
 * PostgreSQL and SQLite still do. No row is read or changed here.
 */

return new class () extends Migration {
    /** The rule an operator sees: a record keeps its asset. */
    private const REFUSE = 'RESTRICT';

    /** The keys that deleted rows, by table and column. */
    private const KEYS = [
        ['basket_components', 'asset_code'],
        ['component_performances', 'asset_code'],
        ['custodian_transfers', 'asset_code'],
        ['exchange_rates', 'from_asset_code'],
        ['exchange_rates', 'to_asset_code'],
        ['settlements', 'asset_code'],
    ];

    public function up(): void
    {
        $this->setRule('CASCADE', self::REFUSE);
    }

    public function down(): void
    {
        $this->setRule(self::REFUSE, 'CASCADE');
    }

    private function setRule(string $from, string $to): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (self::KEYS as [$table, $column]) {
            $keys = DB::select(<<<'SQL'
                SELECT usages.CONSTRAINT_NAME AS name, rules.DELETE_RULE AS rule
                FROM information_schema.KEY_COLUMN_USAGE AS usages
                JOIN information_schema.REFERENTIAL_CONSTRAINTS AS rules
                  ON rules.CONSTRAINT_SCHEMA = usages.CONSTRAINT_SCHEMA
                 AND rules.CONSTRAINT_NAME = usages.CONSTRAINT_NAME
                 AND rules.TABLE_NAME = usages.TABLE_NAME
                WHERE usages.TABLE_SCHEMA = DATABASE()
                  AND usages.TABLE_NAME = ?
                  AND usages.COLUMN_NAME = ?
                  AND usages.REFERENCED_TABLE_NAME = 'assets'
                SQL, [$table, $column]);

            foreach ($keys as $key) {
                if ($key->rule !== $from) {
                    continue;
                }

                // Two statements, because a key cannot be dropped and added
                // again under the same name in one.
                DB::statement("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$key->name}`");
                DB::statement("ALTER TABLE `{$table}` ADD CONSTRAINT `{$key->name}` FOREIGN KEY (`{$column}`) REFERENCES `assets` (`code`) ON DELETE {$to}");
            }
        }
    }
};
