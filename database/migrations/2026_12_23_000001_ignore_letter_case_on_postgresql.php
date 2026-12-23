<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Email addresses and referral codes that ignore letter case, on PostgreSQL.
 *
 * MySQL and MariaDB compare text without looking at letter case. The citext
 * type does the same for a column and for its unique index. The migration also
 * gives blockchain_address_transactions.address_uuid the type of the column it
 * refers to. Nothing runs on any other database.
 *
 * Migrations run in a transaction on PostgreSQL, so a refusal changes nothing.
 */
return new class () extends Migration {
    /** Column widths of the tables before this migration, for down(). */
    private const COLUMNS = [
        ['cardholders', 'email', 255],
        ['cgo_investments', 'email', 255],
        ['cgo_notifications', 'email', 255],
        ['contact_submissions', 'email', 255],
        ['investor_inquiries', 'email', 255],
        ['password_reset_tokens', 'email', 255],
        ['referral_codes', 'code', 8],
        ['subscribers', 'email', 255],
        ['team_invitations', 'email', 255],
        ['user_invitations', 'email', 255],
        ['user_profiles', 'email', 255],
        ['users', 'email', 255],
        ['users', 'referral_code', 8],
    ];

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $this->refuseCopies();
        $this->refuseMalformedReferences();
        $this->createExtension();

        foreach (self::COLUMNS as [$table, $column]) {
            DB::statement("ALTER TABLE \"{$table}\" ALTER COLUMN \"{$column}\" TYPE citext");
        }

        DB::statement('ALTER TABLE "blockchain_address_transactions" ALTER COLUMN "address_uuid" TYPE uuid USING "address_uuid"::uuid');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::COLUMNS as [$table, $column, $width]) {
            DB::statement("ALTER TABLE \"{$table}\" ALTER COLUMN \"{$column}\" TYPE varchar({$width})");
        }

        DB::statement('ALTER TABLE "blockchain_address_transactions" ALTER COLUMN "address_uuid" TYPE varchar(255)');
    }

    /**
     * A unique column cannot hold two values that differ only in letter case.
     * Which of the two rows is right is a decision for a person.
     */
    private function refuseCopies(): void
    {
        foreach (self::COLUMNS as [$table, $column]) {
            foreach (Schema::getIndexes($table) as $index) {
                if (! $index['unique'] || ! in_array($column, $index['columns'], true)) {
                    continue;
                }

                $key = array_map(fn (string $name): string => $name === $column ? "lower(\"{$name}\")" : "\"{$name}\"", $index['columns']);
                $copies = (int) DB::scalar(sprintf(
                    'select count(*) from (select 1 from "%s" where "%s" is not null group by %s having count(*) > 1) as copies',
                    $table,
                    $column,
                    implode(', ', $key),
                ));

                if ($copies > 0) {
                    throw new RuntimeException("The table {$table} has {$copies} values of {$column} stored more than once in different letter case. Keep one row of each and run the migration again.");
                }
            }
        }
    }

    private function refuseMalformedReferences(): void
    {
        $malformed = DB::table('blockchain_address_transactions')
            ->whereRaw("address_uuid !~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'")
            ->count();

        if ($malformed > 0) {
            throw new RuntimeException("The table blockchain_address_transactions has {$malformed} rows whose address_uuid is not an identifier. Correct them and run the migration again.");
        }
    }

    private function createExtension(): void
    {
        if (! DB::table('pg_available_extensions')->where('name', 'citext')->exists()) {
            throw new RuntimeException('FinAegis needs the PostgreSQL extension citext, and this server does not offer it. It is part of the standard contrib package.');
        }

        if (! DB::table('pg_extension')->where('extname', 'citext')->exists()) {
            try {
                DB::statement('CREATE EXTENSION citext');
            } catch (QueryException $refused) {
                throw new RuntimeException('FinAegis needs the PostgreSQL extension citext, and this database user may not create it. Ask the owner of the database to run CREATE EXTENSION citext, then run the migration again.', 0, $refused);
            }
        }

        if (DB::scalar("select to_regtype('citext')") === null) {
            throw new RuntimeException('The PostgreSQL extension citext is installed in a schema that the connection does not search. Move it with ALTER EXTENSION citext SET SCHEMA public, then run the migration again.');
        }
    }
};
