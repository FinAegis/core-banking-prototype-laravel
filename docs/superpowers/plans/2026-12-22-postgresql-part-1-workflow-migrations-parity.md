# PostgreSQL support, part 1: workflow, migrations and schema parity — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every migration builds a correct schema on PostgreSQL, a check proves that schema matches MariaDB, and a non-blocking PostgreSQL workflow runs the server-database test folders on every pull request.

**Architecture:** Four old migrations get a working `pgsql` branch. Two new migrations add, on PostgreSQL only, what two MySQL-only migrations add on MariaDB. The tenancy connections take their driver from the environment. A schema parity command compares a migrated MariaDB database with a migrated PostgreSQL database, using Laravel's schema introspection, a type normaliser and an allowlist file. A new workflow modelled on `mariadb-compat.yml` runs the tests and the parity command.

**Tech Stack:** Laravel 12, PHP 8.4, Pest, PostgreSQL 15 (CI) and 14 (local cluster), MariaDB 11.4 (CI) and 10.9 (local), GitHub Actions, Python 3 for the job summary.

**Spec:** `docs/superpowers/specs/2026-12-22-postgresql-support-design.md` (part 1 of 6; parts 2 to 6 get their own plans after this one merges, because they depend on what part 1 finds).

## Global Constraints

- Zelta stays on MariaDB. Nothing in this work may change Zelta's data or how Zelta behaves.
- A fix that needs a different schema on PostgreSQL goes into a `pgsql` branch of a new migration, never into an edited old migration's MySQL path. The four failing old migrations may be edited inside their `pgsql` branch only.
- Every pull request of this work keeps the required MySQL 8 jobs green and the MariaDB workflow at zero failures.
- Supported PostgreSQL versions are 15 and newer; CI tests on 15.
- The PostgreSQL workflow is non-blocking (`continue-on-error`) until part 6.
- The PostgreSQL server in CI runs with `max_locks_per_transaction=1024`, `fsync=off`, `synchronous_commit=off`, `full_page_writes=off` and `lock_timeout=60s`.
- Never print a database password or a whole config section. Never run `route:cache` or `config:cache`.
- Commit messages end with the line `Co-Authored-By: Claude Opus 5.6 <noreply@anthropic.com>`.
- Code style: `declare(strict_types=1);`, PHPStan level 8 on changed files including tests, php-cs-fixer with `--config=.php-cs-fixer.php`, PSR-12 for `app/`.

## Local setup used by every task

- A worktree of the branch `feat/postgresql-support`. `vendor`, `.env` and `public/build` are already in place.
- A scratch PostgreSQL server at `127.0.0.1:5544`, user `postgres`, no password, started with `max_locks_per_transaction=1024`, `lock_timeout=60s` and `fsync`, `synchronous_commit` and `full_page_writes` off.
- `$PG` in the commands below stands for the prefix `env DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5544 DB_DATABASE=finaegis_test DB_USERNAME=postgres DB_PASSWORD=`, typed out in full (zsh does not split a variable into words). Tests run with `--configuration=phpunit.ci-optimized.xml`, because `phpunit.xml` has a 10 second limit that a first PostgreSQL migration can exceed.
- MariaDB 10.9 at `127.0.0.1:3306`, user `root`, password `root`, scratch database `finaegis_parity`.

## Review Focus

1. A PostgreSQL-only migration that runs on MariaDB or MySQL and changes Zelta's schema. Expected: on any other driver its `up()` runs no query. Pinned by `PostgresqlOnlyMigrationsTest` in Task 2.
2. Zelta's configuration resolving to another tenancy driver or charset. Expected: with `DB_CONNECTION=mariadb` and no `DB_TENANCY_DRIVER`, the three tenancy connections stay `mariadb` with `utf8mb4`. Pinned in Task 3.
3. A parity check that passes because it read no tables, or read every database on the MariaDB server. Expected: zero tables is a failure, and only the connection's own database or `public` schema is read. Pinned in Tasks 4 and 5, and checked by the table counts in Task 5 step 6.
4. The parity command printing a database password from the URL it was given. Expected: output names only the driver and the database. Pinned in Task 5.
5. A job summary that says "0 failing tests" when no test ran. Expected: the summary script exits non-zero when it finds no test cases. Pinned in Task 6.

---

### Task 1: The four migrations that fail on PostgreSQL

**Files:**
- Modify: `database/migrations/2025_06_17_083000_add_basket_type_to_assets_table.php` (`up()`, add an `elseif` for `pgsql` before the MySQL `else`)
- Modify: `database/migrations/2025_06_22_000001_add_performance_indexes.php` (`indexExists()`)
- Modify: `database/migrations/2025_07_03_212848_add_kyc_statuses_to_cgo_investments_table.php` (`up()`, `pgsql` branch)
- Modify: `database/migrations/2025_07_03_213024_make_kyc_level_nullable_in_users_table.php` (`up()`, `pgsql` branch)
- Test: `tests/Feature/Database/PostgresqlMigrationsTest.php`

**Interfaces:**
- Produces: the test file and its helper `pgCheckDefinition(string $table, string $constraint): string` (returns `pg_get_constraintdef` of the named check constraint, or `''`). Task 2 adds tests to this file.

- [ ] **Step 1: See the first failure**

Run: `/usr/lib/postgresql/14/bin/psql -h 127.0.0.1 -p 5544 -U postgres -qc "DROP DATABASE IF EXISTS finaegis_pg" -c "CREATE DATABASE finaegis_pg" && DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5544 DB_DATABASE=finaegis_pg DB_USERNAME=postgres DB_PASSWORD= php artisan migrate:fresh --force 2>&1 | tail -5`
Expected: FAIL in `2025_06_17_083000_add_basket_type_to_assets_table` with `syntax error at or near "MODIFY"`.

- [ ] **Step 2: Write the test file**

Every test in the file starts with `if (DB::connection()->getDriverName() !== 'pgsql') { $this->markTestSkipped('Checks the PostgreSQL branch of the migrations.'); }` in a `beforeEach`. Tests and assertions:

```php
it('lets an asset be a basket', function () {
    expect(pgCheckDefinition('assets', 'assets_type_check'))
        ->toContain("'basket'")->toContain("'fiat'")->toContain("'custom'");
});

it('has the performance indexes', function () {
    expect(Schema::hasIndex('account_balances', 'idx_account_asset_balance'))->toBeTrue()
        ->and(Schema::hasIndex('accounts', 'idx_account_frozen_status'))->toBeTrue();
});

it('accepts the identity check statuses on CGO investments', function () {
    $definition = pgCheckDefinition('cgo_investments', 'cgo_investments_status_check');
    foreach (['pending', 'confirmed', 'cancelled', 'refunded', 'kyc_required', 'aml_review', 'payment_failed', 'expired'] as $status) {
        expect($definition)->toContain("'{$status}'");
    }
});

it('lets a user have no identity check level', function () {
    expect(pgCheckDefinition('users', 'users_kyc_level_check'))->toContain("'none'")
        ->and(collect(Schema::getColumns('users'))->firstWhere('name', 'kyc_level')['nullable'])->toBeTrue();
});
```

- [ ] **Step 3: Fix the four migrations**

Laravel builds `enum()` on PostgreSQL as `varchar` plus a check constraint `<table>_<column>_check`, so each `pgsql` branch drops that constraint (`DROP CONSTRAINT IF EXISTS`) and adds it back with the full value list. Value lists: `assets_type_check` is `fiat, crypto, commodity, custom, basket`; `cgo_investments_status_check` is the eight statuses in the test; `users_kyc_level_check` is `none, basic, enhanced, full`. The existing `ALTER TYPE ... _enum` lines are removed. In `add_performance_indexes`, `indexExists()` keeps `SHOW INDEX` for `mysql` and `mariadb` and uses `Schema::hasIndex($table, $index)` for `pgsql`. The `down()` methods need no change.

- [ ] **Step 4: Migrate until it passes**

Run the Step 1 command again.
Expected: every migration `DONE`, exit code 0. If another migration fails, it is outside this plan's list: fix it the same way inside its `pgsql` branch and add a `Ruling:` line to the ledger.

- [ ] **Step 5: Run the test on PostgreSQL and on SQLite**

Run: `$PG ./vendor/bin/pest tests/Feature/Database/PostgresqlMigrationsTest.php --configuration=phpunit.ci-optimized.xml`
Expected: 4 passed.
Run: `./vendor/bin/pest tests/Feature/Database/PostgresqlMigrationsTest.php`
Expected: 4 skipped.

- [ ] **Step 6: Commit**

```bash
git add database/migrations/2025_06_17_083000_add_basket_type_to_assets_table.php database/migrations/2025_06_22_000001_add_performance_indexes.php database/migrations/2025_07_03_212848_add_kyc_statuses_to_cgo_investments_table.php database/migrations/2025_07_03_213024_make_kyc_level_nullable_in_users_table.php tests/Feature/Database/PostgresqlMigrationsTest.php
git commit -m "fix(db): make the four failing migrations work on PostgreSQL"
```

### Task 2: PostgreSQL-only migrations for the two silent MySQL branches

**Files:**
- Create: `database/migrations/2026_12_22_000001_add_postgresql_one_live_iap_subscription_index.php`
- Create: `database/migrations/2026_12_22_000002_widen_asset_codes_on_postgresql.php`
- Modify: `tests/Feature/Database/PostgresqlMigrationsTest.php`
- Test: `tests/Feature/Database/PostgresqlOnlyMigrationsTest.php`

**Interfaces:**
- Consumes: `pgCheckDefinition()` and the skip rule from Task 1.
- Produces: the index name `iap_subscriptions_one_live_per_user`, which Task 5's allowlist names.

- [ ] **Step 1: Write the failing tests**

In `PostgresqlMigrationsTest.php`:

```php
it('allows one live store subscription per user', function () {
    // Insert through DB::table with the columns iap_subscriptions requires.
    // A second row for the same user with status 'trialing' throws
    // UniqueConstraintViolationException (run it inside DB::transaction() so
    // the test's own transaction survives). A row with status 'expired' next
    // to the live one is accepted.
});

it('keeps asset codes 50 characters long, required, with their delete rules', function () {
    // For each column below: character_maximum_length 50 and is_nullable NO,
    // read from information_schema.columns.
    // assets.code, basket_assets.code, account_balances.asset_code,
    // basket_components.asset_code, basket_performances.basket_asset_code,
    // basket_values.basket_asset_code, component_performances.asset_code,
    // custodian_transfers.asset_code, exchange_rates.from_asset_code,
    // exchange_rates.to_asset_code, settlements.asset_code.
    // Delete rules from information_schema.referential_constraints stay:
    // basket_values and basket_performances CASCADE, all the others NO ACTION.
});
```

The live statuses are exactly `active`, `trialing`, `past_due`, `grace_period` and `paused` (the MySQL generated column in `2026_05_10_180001_create_iap_subscriptions_table`).

`PostgresqlOnlyMigrationsTest.php` skips when the driver is `pgsql` and otherwise asserts, for both new migration files:

```php
$migration = require database_path('migrations/2026_12_22_000001_add_postgresql_one_live_iap_subscription_index.php');
expect(DB::pretend(fn () => $migration->up()))->toBe([]);
```

- [ ] **Step 2: Run the tests to see them fail**

Run: `$PG ./vendor/bin/pest tests/Feature/Database/PostgresqlMigrationsTest.php --configuration=phpunit.ci-optimized.xml`
Expected: the two new tests FAIL (no unique violation; length 20 or 10).
Run: `./vendor/bin/pest tests/Feature/Database/PostgresqlOnlyMigrationsTest.php`
Expected: FAIL, the migration files do not exist.

- [ ] **Step 3: Write the two migrations**

Both return at once unless `DB::connection()->getDriverName() === 'pgsql'`.
- `..._000001`: `CREATE UNIQUE INDEX iap_subscriptions_one_live_per_user ON iap_subscriptions (user_id) WHERE status IN ('active','trialing','past_due','grace_period','paused')`; `down()` drops it on `pgsql`.
- `..._000002`: finds every column with a foreign key to `assets(code)` or `basket_assets(code)` (from `information_schema`), adds the extra columns the MySQL branch of `2025_08_14_093523` lists when the table and column exist, and runs `ALTER TABLE <t> ALTER COLUMN <c> TYPE varchar(50)` on each, plus `assets.code` and `basket_assets.code`. It does not touch nullability or foreign keys; widening a `varchar` keeps both. `down()` does nothing (narrowing could cut data).

- [ ] **Step 4: Run all three checks again**

Run the Task 1 Step 1 migrate command, then the two Step 2 commands.
Expected: migrate exit 0; `PostgresqlMigrationsTest` 6 passed on PostgreSQL; `PostgresqlOnlyMigrationsTest` 2 passed on SQLite.

- [ ] **Step 5: Commit**

```bash
git add database/migrations/2026_12_22_000001_add_postgresql_one_live_iap_subscription_index.php database/migrations/2026_12_22_000002_widen_asset_codes_on_postgresql.php tests/Feature/Database/PostgresqlMigrationsTest.php tests/Feature/Database/PostgresqlOnlyMigrationsTest.php
git commit -m "fix(db): add on PostgreSQL what two MySQL-only migrations add"
```

### Task 3: Tenancy connections follow the database driver

**Files:**
- Modify: `config/database.php` (`central`, `tenant_template`, `tenant`)
- Modify: `.env.example`, `.env.production.example` (one commented line each, next to `DB_CONNECTION`)
- Test: `tests/Unit/Config/DatabaseTenancyDriverTest.php`

**Interfaces:**
- Produces: env variable `DB_TENANCY_DRIVER`. Default: `pgsql` when `DB_CONNECTION=pgsql`, otherwise `mariadb`.

- [ ] **Step 1: Write the failing test**

`uses(Tests\TestCase::class)`. A helper sets `DB_CONNECTION`, `DB_TENANCY_DRIVER` and `DB_CHARSET` in `$_SERVER`, `$_ENV` and `putenv()` (unset when null), loads `require base_path('config/database.php')`, and restores the previous values in a `finally`.

```php
it('keeps the tenancy connections on MariaDB by default', function () {
    $config = loadDatabaseConfig(['DB_CONNECTION' => 'mariadb', 'DB_TENANCY_DRIVER' => null, 'DB_CHARSET' => null]);
    foreach (['central', 'tenant_template', 'tenant'] as $name) {
        expect($config['connections'][$name]['driver'])->toBe('mariadb')
            ->and($config['connections'][$name]['charset'])->toBe('utf8mb4');
    }
});

it('moves the tenancy connections to PostgreSQL with the database', function () {
    $config = loadDatabaseConfig(['DB_CONNECTION' => 'pgsql', 'DB_TENANCY_DRIVER' => null, 'DB_CHARSET' => null]);
    foreach (['central', 'tenant_template', 'tenant'] as $name) {
        expect($config['connections'][$name]['driver'])->toBe('pgsql')
            ->and($config['connections'][$name]['charset'])->toBe('utf8')
            ->and($config['connections'][$name]['search_path'])->toBe('public');
    }
});

it('lets the tenancy driver be set on its own', function () {
    $config = loadDatabaseConfig(['DB_CONNECTION' => 'mariadb', 'DB_TENANCY_DRIVER' => 'mysql', 'DB_CHARSET' => null]);
    expect($config['connections']['central']['driver'])->toBe('mysql');
});
```

- [ ] **Step 2: Run it to see it fail**

Run: `./vendor/bin/pest tests/Unit/Config/DatabaseTenancyDriverTest.php`
Expected: the second and third tests FAIL with `mariadb` instead of `pgsql` or `mysql`.

- [ ] **Step 3: Implement**

At the top of `config/database.php`, compute `$tenancyDriver = (string) env('DB_TENANCY_DRIVER', env('DB_CONNECTION') === 'pgsql' ? 'pgsql' : 'mariadb');`. The three connections use it for `driver`, use `env('DB_CHARSET', $tenancyDriver === 'pgsql' ? 'utf8' : 'utf8mb4')` for `charset`, use `env('DB_PORT', $tenancyDriver === 'pgsql' ? '5432' : '3306')` for `port`, and gain `'search_path' => 'public'` and `'sslmode' => 'prefer'` (ignored by the MySQL drivers). The `.env` example line: `# DB_TENANCY_DRIVER=mariadb  # driver of the tenancy connections; follows DB_CONNECTION=pgsql on its own`.

- [ ] **Step 4: Run it to see it pass, and check the app still boots on both databases**

Run: `./vendor/bin/pest tests/Unit/Config/DatabaseTenancyDriverTest.php`
Expected: 3 passed.
Run: `php artisan about --only=environment >/dev/null && echo ok` and the same with the `PG` prefix.
Expected: `ok` twice.

- [ ] **Step 5: Commit**

```bash
git add config/database.php .env.example .env.production.example tests/Unit/Config/DatabaseTenancyDriverTest.php
git commit -m "feat(db): tenancy connections follow the database driver"
```

### Task 4: Type normaliser, schema diff and allowlist

**Files:**
- Create: `app/Infrastructure/Database/SchemaParity/ColumnTypeNormaliser.php`
- Create: `app/Infrastructure/Database/SchemaParity/SchemaDiff.php`
- Create: `app/Infrastructure/Database/SchemaParity/ParityAllowlist.php`
- Test: `tests/Unit/Infrastructure/Database/SchemaParity/ColumnTypeNormaliserTest.php`, `SchemaDiffTest.php`, `ParityAllowlistTest.php`

**Interfaces:**
- Produces:
  - The snapshot shape every class shares: `array<string, array{columns: array<string, array{type: string, nullable: bool, generated: bool}>, indexes: list<string>, foreign_keys: array<string, string>}>`, keyed by table name. Index entries look like `primary(id)`, `unique(account_uuid,asset_code)` and `index(asset_code)`. Foreign key keys look like `(asset_code) -> assets(code)`, and the value is the delete rule: `restrict` (also for `no action`), `cascade`, `set null` or `set default`.
  - `ColumnTypeNormaliser::normalise(string $type, ?array $enumValues = null): string`
  - `SchemaDiff::compare(array $left, array $right, string $leftName, string $rightName): list<string>` (sorted)
  - `ParityAllowlist::apply(list<string> $differences, array<string, string> $allowlist): array{unexplained: list<string>, unused: list<string>}`

- [ ] **Step 1: Write the failing tests**

Normaliser cases (input type, then expected):

| Input | Expected |
|---|---|
| `tinyint(1)`, `boolean` | `bool` |
| `tinyint(3) unsigned`, `smallint`, `smallint(6)` | `int16` |
| `int(11)`, `mediumint(9)`, `integer` | `int32` |
| `bigint(20) unsigned`, `bigint` | `int64` |
| `decimal(20,8)`, `numeric(20,8)` | `decimal(20,8)` |
| `double`, `float`, `real`, `double precision` | `float` |
| `varchar(50)`, `character varying(50)` | `string(50)` |
| `char(36)`, `character(36)` | `char(36)` |
| `text`, `mediumtext`, `longtext`, `json`, `jsonb` | `text` |
| `timestamp`, `datetime`, `timestamp(0) without time zone`, `timestamp(0) with time zone` | `timestamp` |
| `date` | `date` |
| `uuid` | `uuid` |
| `blob`, `longblob`, `varbinary(255)`, `bytea` | `binary` |
| `enum('b','a')` | `enum:a,b` |
| `character varying(255)` with `$enumValues = ['b', 'a']` | `enum:a,b` |
| `point` (anything unmapped) | `point` (lowercased, unchanged) |

Diff cases: equal snapshots give `[]`; a table only on the right gives `table t: only on pgsql`; and each of these lines appears exactly as written for its case:
`column t.c: only on mariadb`, `column t.c: type string(50) on mariadb, string(20) on pgsql`, `column t.c: nullable yes on mariadb, no on pgsql`, `column t.c: generated on mariadb only`, `index t unique(user_id): only on pgsql`, `foreign key t (asset_code) -> assets(code): only on mariadb`, `foreign key t (asset_code) -> assets(code): on delete cascade on mariadb, restrict on pgsql`.

Allowlist cases: an allowlisted difference is not unexplained; an allowlist entry that matches no difference is in `unused`; an empty reason throws `InvalidArgumentException`.

- [ ] **Step 2: Run them to see them fail**

Run: `./vendor/bin/pest tests/Unit/Infrastructure/Database/SchemaParity`
Expected: FAIL, classes not found.

- [ ] **Step 3: Implement the three classes**

Pure PHP, no database access, `final` classes with static methods. The normaliser lowercases and trims, then maps by the table above.

- [ ] **Step 4: Run them to see them pass**

Run: `./vendor/bin/pest tests/Unit/Infrastructure/Database/SchemaParity && XDEBUG_MODE=off vendor/bin/phpstan analyse --memory-limit=2G app/Infrastructure/Database/SchemaParity tests/Unit/Infrastructure/Database/SchemaParity`
Expected: all passed; PHPStan no errors.

- [ ] **Step 5: Commit**

```bash
git add app/Infrastructure/Database/SchemaParity tests/Unit/Infrastructure/Database/SchemaParity
git commit -m "feat(db): schema parity type normaliser, diff and allowlist"
```

### Task 5: Schema snapshot, the parity command and the allowlist

**Files:**
- Create: `app/Infrastructure/Database/SchemaParity/SchemaSnapshot.php`
- Create: `app/Console/Commands/DatabaseSchemaParityCommand.php`
- Create: `database/schema-parity-allowlist.php`
- Test: `tests/Feature/Console/DatabaseSchemaParityCommandTest.php`

**Interfaces:**
- Consumes: the three Task 4 classes and the snapshot shape.
- Produces:
  - `SchemaSnapshot::fromConnection(Illuminate\Database\Connection $connection): array` (the snapshot shape). Throws `RuntimeException` when it finds no tables.
  - Command `db:schema-parity {left : URL of the reference database} {right : URL of the database to compare} {--allowlist=database/schema-parity-allowlist.php}`. Exit 0 when nothing is unexplained and nothing in the allowlist is unused, otherwise exit 1.
  - `database/schema-parity-allowlist.php` returns `array<string, string>`: an exact difference line from `SchemaDiff` mapped to one sentence that says why the difference is accepted.

- [ ] **Step 1: Write the failing feature test**

Two SQLite files under `storage/framework/testing/` (created and deleted by the test), opened through the command with `sqlite:///<absolute path>` URLs.

```php
it('passes when both databases have the same schema', function () { /* same table in both; exit 0; output names the table count of each side */ });
it('fails and names the difference when a column is missing', function () { /* exit 1; output contains "column t.c: only on" */ });
it('fails when the allowlist has an entry that no longer matches', function () { /* temp allowlist file with one stale entry; exit 1; output contains the entry */ });
it('fails when a database has no tables', function () { /* exit 1 */ });
it('never prints the database URL', function () { /* output does not contain either URL string */ });
```

- [ ] **Step 2: Run it to see it fail**

Run: `./vendor/bin/pest tests/Feature/Console/DatabaseSchemaParityCommandTest.php`
Expected: FAIL, command not found.

- [ ] **Step 3: Implement**

- The command parses each URL's scheme with `Illuminate\Support\ConfigurationUrlParser`, takes `config("database.connections.{$driver}")` merged with `['url' => $url]`, and opens it with `DB::connectUsing('schema_parity_left' | 'schema_parity_right', $config, true)`. Output names a side as its driver plus database name, never the URL.
- `SchemaSnapshot` reads only the connection's own tables: `getTableListing('public', false)` on `pgsql`, `getTableListing($connection->getDatabaseName(), false)` on `mysql` and `mariadb`, `getTableListing(null, false)` on `sqlite`. It skips plain indexes named `*_foreign` on `mysql` and `mariadb` whose columns equal a foreign key's columns, because InnoDB creates those by itself. On `pgsql` it reads check constraints named `<table>_<column>_check` from `pg_constraint` (`pg_get_constraintdef`) and passes their quoted values to the normaliser as `$enumValues`.

- [ ] **Step 4: Run it to see it pass**

Run: `./vendor/bin/pest tests/Feature/Console/DatabaseSchemaParityCommandTest.php`
Expected: 5 passed.

- [ ] **Step 5: Compare the real schemas**

Run: `mariadb -h127.0.0.1 -P3306 -uroot -proot -e "DROP DATABASE IF EXISTS finaegis_parity; CREATE DATABASE finaegis_parity"`, then `DB_CONNECTION=mariadb DB_USERNAME=root DB_PASSWORD=root DB_DATABASE=finaegis_parity php artisan migrate:fresh --force`, then the Task 1 Step 1 command, then `php artisan db:schema-parity mariadb://root:root@127.0.0.1:3306/finaegis_parity pgsql://postgres@127.0.0.1:5544/finaegis_pg > $S/parity-1.txt; tail -40 $S/parity-1.txt`.
Expected: exit 1 with a list of differences, and about 400 tables on each side (not about 800, which would mean other databases were read).

- [ ] **Step 6: Sort every difference**

Each line goes to exactly one of three places, and the ledger gets one `Ruling:` line per group of similar lines:
- The normaliser is missing a mapping for two types that mean the same Laravel column type: add the pair to the Task 4 normaliser test first, then to the normaliser.
- PostgreSQL lacks something MariaDB has on purpose: add it in a new `pgsql`-only migration, with a test in `PostgresqlMigrationsTest` (the Task 2 pattern).
- The difference is accepted: add the exact line to the allowlist with a reason. Expected entries include the IAP index (`unique(active_user_id)` and the generated column on MariaDB, `unique(user_id)` partial on PostgreSQL), the Pulse `key_hash` column (`char(16)` binary on MariaDB, `uuid` on PostgreSQL), and the changes the MySQL branch of `2025_08_14_093523` and `2025_06_17_083000` made by accident (nullable asset code columns, nullable `assets.type`, `cascade` delete rules), which the design decided not to copy.

Repeat Step 5 until it exits 0.

- [ ] **Step 7: Commit**

```bash
git add app/Infrastructure/Database/SchemaParity/SchemaSnapshot.php app/Console/Commands/DatabaseSchemaParityCommand.php database/schema-parity-allowlist.php tests/Feature/Console/DatabaseSchemaParityCommandTest.php
git commit -m "feat(db): schema parity check between MariaDB and PostgreSQL"
```

Also add any migration, normaliser mapping and test from Step 6 to this commit or to one before it.

### Task 6: The PostgreSQL workflow

**Files:**
- Create: `.github/workflows/postgresql-compat.yml`
- Create: `bin/test-failures` (Python 3, executable)
- Modify: `.github/workflows/mariadb-compat.yml` (its "List MariaDB failures" step calls `bin/test-failures`)
- Modify: `CHANGELOG.md` (`## [Unreleased]`)

**Interfaces:**
- Consumes: the `db:schema-parity` command from Task 5.
- Produces: `bin/test-failures "<title>" "<glob>"` writes a markdown summary to stdout (title, test case count, failing count, a table of at most 200 rows with file, test and the first SQLSTATE or message line) and exits 2 when the glob holds no test case.

- [ ] **Step 1: Check the summary script on its edge cases**

Write `bin/test-failures` by moving the Python from `mariadb-compat.yml`, plus the case count and the exit code. Run it on a JUnit file with one failure, on a JUnit file with only passes, and on an empty directory, all made by hand in `$S`.
Expected: "Failing tests: 1" with one row; "Failing tests: 0" and exit 0; exit 2.

- [ ] **Step 2: Write the workflow**

Three jobs, all `continue-on-error: true`, on `pull_request`, `push` to `main` and `workflow_dispatch`, with their own `concurrency` group. PHP setup as in `mariadb-compat.yml` with `pgsql, pdo_pgsql` added to the extensions. Each job starts PostgreSQL 15 in a step: `docker run -d --name pg -p 5432:5432 -e POSTGRES_PASSWORD=postgres -e POSTGRES_DB=testing postgres:15 -c max_locks_per_transaction=1024 -c fsync=off -c synchronous_commit=off -c full_page_writes=off -c lock_timeout=60s`, then waits until `docker exec pg pg_isready -U postgres` succeeds (at most 60 seconds). Env: `DB_CONNECTION=pgsql`, `DB_HOST=127.0.0.1`, `DB_PORT=5432`, `DB_DATABASE=testing`, `DB_USERNAME=postgres`, `DB_PASSWORD=postgres`.
- `feature-tests-postgresql`: the same `api`, `core` and `extended` shards and commands as `mariadb-compat.yml`.
- `other-suites-postgresql`: `./bin/pest-batch tests/Integration`, then `CONFIG_FILE=phpunit.security.xml ./bin/pest-batch tests/Security`, then `./vendor/bin/pest --testsuite=MultiConnection --log-junit=junit/multi.xml`, each with its own JUnit file and none stopping the next.
- `schema-parity`: a `mariadb:11.4` service as in `mariadb-compat.yml` with a `parity` database, plus PostgreSQL as above with `POSTGRES_DB=parity`; `migrate:fresh` on each with its own env in its own step; then `php artisan db:schema-parity mariadb://root:root@127.0.0.1:3306/parity pgsql://postgres:postgres@127.0.0.1:5432/parity`.
The first two jobs end with `bin/test-failures` into `$GITHUB_STEP_SUMMARY`. (Changed while building: the script reads PHPUnit's event log and not a JUnit report, because after a test whose preparation fails Pest 3 leaves every later test out of the report.)

- [ ] **Step 3: Validate the YAML and run the jobs' commands locally**

Run: `python3 -c "import yaml,sys; [yaml.safe_load(open(f)) for f in sys.argv[1:]]" .github/workflows/postgresql-compat.yml .github/workflows/mariadb-compat.yml && echo ok`
Expected: `ok`.
Run the `other-suites-postgresql` commands locally with the `PG` prefix, output to `$S/part1-other.log`.
Expected: they run to the end; failures are allowed and are counted for the pull request description.

- [ ] **Step 4: Record the baseline for part 2**

Run in the background: the three feature shards' commands locally with the `PG` prefix, five processes (`PEST_PARALLEL=true`), JUnit files in `$S/part1-junit/`, then `bin/test-failures "Feature tests on PostgreSQL" "$S/part1-junit/*.xml" > $S/part1-baseline.md`.
Expected: fewer failures than the recon (about 230), with no "value too long" failures for asset or basket codes left. The count and the top causes go into the pull request description.

- [ ] **Step 5: CHANGELOG and commit**

`## [Unreleased]` gets one entry under Added, in plain sentences: FinAegis now builds its whole schema on PostgreSQL 15 or newer, a new non-blocking workflow tests every change on PostgreSQL, and a schema check compares it with MariaDB.

```bash
git add .github/workflows/postgresql-compat.yml .github/workflows/mariadb-compat.yml bin/test-failures CHANGELOG.md
git commit -m "ci: PostgreSQL compatibility workflow and schema parity job"
```

## Finishing

- Full checks on the branch: `./vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.php`, `./vendor/bin/phpcs --standard=PSR12 app/Infrastructure/Database app/Console/Commands/DatabaseSchemaParityCommand.php`, PHPStan on every changed PHP file, and the SQLite unit job's folders through `./bin/pest-batch`.
- MariaDB stays at zero failures: run `tests/Feature/Database` and `tests/Feature/Console/DatabaseSchemaParityCommandTest.php` on the local MariaDB.
- One final reviewer (feature-dev:code-reviewer, opus) reads the whole branch, then the post-phase review checks the `.env` comments and the CHANGELOG entry.
- Pull request: the parity result, the baseline failure count and causes, and a link to the design. After green CI, merge.
