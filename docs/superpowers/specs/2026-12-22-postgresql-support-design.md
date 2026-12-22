# PostgreSQL support for FinAegis

Date: 2026-12-22. Owner decision: 2026-12-21 and 2026-12-22.

## Why

FinAegis runs on MySQL 8 and MariaDB 11.4 today. Production (Zelta) runs MariaDB 11.4 through Laravel's `mariadb` driver. The required CI jobs run MySQL 8, and the non-blocking `mariadb-compat.yml` workflow runs the feature suite on MariaDB 11.4. That workflow had no failures on 2026-12-20 (run 50656062094, commit 31ae1abee). The owner chose to make the whole platform work on both MySQL and PostgreSQL, so that a project can start on either and the platform is not split into "works everywhere" and "MySQL only" parts.

Zelta stays on MariaDB. Nothing in this work may change Zelta's data or how Zelta behaves. In this document "MySQL" means both MySQL 8 and MariaDB 11.4 unless one of them is named.

## Goals

- Every migration, including the tenant migrations in `database/migrations/tenant/`, runs on a fresh PostgreSQL database and builds the same schema as on MySQL.
- The test folders that run on MySQL in CI today also pass on PostgreSQL: `tests/Feature`, `tests/Integration`, `tests/MultiConnection` and `tests/Security`.
- A PostgreSQL CI workflow tests every pull request. It starts as non-blocking and becomes a required check once it is green.
- Guard tests stop new MySQL-only code from coming back.
- The docs, the `.env` examples, `docker-compose.yml`, the Helm chart and the public site texts describe PostgreSQL support truthfully once it is real.

## Non-goals

- Moving Zelta or the demo site to PostgreSQL.
- Moving existing MySQL data into PostgreSQL. A PostgreSQL install always starts from an empty database.
- Running the SQLite test folders (`tests/Unit`, `tests/Domain`, `tests/Console` and the other folders the CI unit job runs) on PostgreSQL. They keep running on SQLite.
- Making the non-blocking MariaDB workflow green. It may get better as a side effect.
- Using PostgreSQL-only features (native enum types, `citext`, JSON path operators) where a portable form exists.

## Anti-goals

These would make the work a failure even if every test passed.

- A schema change on MySQL that alters existing Zelta columns, indexes or data. A fix that needs a different schema on PostgreSQL goes into a `pgsql` branch of a new migration, never into an edited old migration's MySQL path.
- A change in behaviour on MySQL or MariaDB. Every shared code change must keep the result identical, proved by the required MySQL 8 jobs and by the MariaDB workflow, which must stay at zero failures on every pull request of this work. Shared helpers are tested on SQLite, MySQL 8, MariaDB 11.4 and PostgreSQL. For example, the JSON operator `->>` works on MySQL 8 but not on MariaDB.
- A financial flow (ledger postings, SEPA, card top-ups and withdrawals, subscriptions) that is less safe under concurrency on PostgreSQL than on MySQL.
- Silencing a failing test on PostgreSQL by skipping it. A skip is allowed only for a test that checks a MySQL-only feature, and it needs a comment that says why.

## What the recon found

The recon ran on 2026-12-21 against PostgreSQL 14.8 on origin/main 31ae1abee, in a throwaway worktree. None of the recon edits are kept.

Migrations: 4 of 427 migrations fail on PostgreSQL. All four have a `pgsql` branch that assumes native enum types (`ALTER TYPE ... ADD VALUE`) or use `SHOW INDEX`. Laravel builds `enum()` on PostgreSQL as `varchar` plus a check constraint named `<table>_<column>_check`, so the fix is to drop and re-add that check constraint.

- `2025_06_17_083000_add_basket_type_to_assets_table` (adds `basket` to `assets_type_check`)
- `2025_06_22_000001_add_performance_indexes` (`indexExists()` must use `Schema::hasIndex()`)
- `2025_07_03_212848_add_kyc_statuses_to_cgo_investments_table` (`cgo_investments_status_check`)
- `2025_07_03_213024_make_kyc_level_nullable_in_users_table` (`users_kyc_level_check`)

Four more migrations have a MySQL-only branch and nothing for PostgreSQL, so the PostgreSQL schema silently differs.

- `2026_05_10_180001_create_iap_subscriptions_table` adds the generated column `active_user_id` and the unique key `uniq_iap_active_per_user`, which allow only one live store subscription per user. PostgreSQL needs a partial unique index on `user_id` for the same five statuses.
- `2025_08_14_093523_increase_assets_code_column_length` and `2025_08_14_072230_increase_basket_assets_code_column_length` widen `assets.code`, `basket_assets.code` and every column that references them to 50 characters. On PostgreSQL they stay short, and 56 basket tests fail with "value too long".
- `2025_07_06_235118_create_liquidity_pool_tables` only sets a MySQL lock wait timeout. Nothing is needed there.

Tests: in the folders that run on MySQL in CI, about 8,400 tests ran on PostgreSQL. About 230 failed, in about 75 test files, so about 97 percent already pass. The failures come from a few shared causes.

1. Insert, catch the unique error, then carry on. 29 files catch `UniqueConstraintViolationException` or `QueryException` and keep working, for example `SepaInboundHandler`, `SepaApprovals`, `SepaExceptionQueue`, `SanctionsReports`, `IbanAllocator`, the Lepo card code, `PrivyAccountLinker` and the IAP code. MySQL lets a transaction go on after a failed statement. PostgreSQL marks the whole transaction as failed, and every later statement fails with SQLSTATE 25P02 until rollback. In tests every test runs inside a transaction, so this shows up everywhere. In production it breaks whenever the catch runs inside `DB::transaction()`. `TracingMiddleware` makes it worse because it writes the trace in a `finally` block, so the real error is hidden behind a 25P02 error. About 73 failing tests.
2. Identifier columns that get values in another format. Laravel builds `uuid()` as `char(36)` on MySQL 8, and as the native `uuid` type on MariaDB 11.4 and PostgreSQL. Both native types refuse to store anything that is not a valid identifier, so Zelta already refuses such inserts. The difference is in reads. MariaDB answers a comparison with a malformed value by finding no rows, while PostgreSQL fails the whole query. The code uses prefixed ids such as `txn_...`, `wallet_...`, `escrow-...` and `reputation_did:...` as aggregate ids, and Spatie reads them from the `snapshots` table, whose `aggregate_uuid` is a `uuid` column. A lookup by a malformed id (for example a route parameter) gives a 500 error instead of "not found". The same cause gives `operator does not exist: uuid = character varying` and `function lower(uuid) does not exist`. About 33 failing tests in the MySQL folders, and about 170 more in the SQLite folders when they are run on PostgreSQL.
3. Row locks on aggregates. PostgreSQL refuses `FOR UPDATE` together with `count()`, `max()` and other aggregates. Five places do this: `IapSubscriptionService` (around line 951), `GooglePlayWebhookController` (around line 498), `AppleNotificationsWebhookController` (around line 663), `CardWaitlistController` (line 38) and the `pending_signing_requests` count in the hardware wallet code. The IAP code also relies on MySQL locking the gap when no row exists yet, which PostgreSQL does not do. About 40 failing tests.
4. MySQL-only SQL text. About 20 places use `TIMESTAMPDIFF`, `JSON_EXTRACT`, `DATE_FORMAT`, `CURDATE`, `ON DUPLICATE KEY UPDATE`, `SHOW STATUS`, `SHOW INDEX` or `information_schema.processlist`. Twelve raw queries quote strings with double quotes, which PostgreSQL reads as column names (`column "completed" does not exist`). Many places branch "if SQLite, else MySQL" and so take the MySQL path on PostgreSQL. Known places include `WorkflowMonitoringController`, `TransactionStatusController`, `MultiCustodianTransferService`, `SettlementService`, `RefundProcessingService`, `PortfolioSnapshotResource`, `TransactionReversalController`, the BIAN `PaymentInitiationController`, `RegulatoryReportingService`, `AccountGrowthChart`, `RecentTransactionsChart`, `EventStoreService`, `TurnoverRepository`, `PerformanceReportService`, `PrometheusExporter`, `DynamicRateLimitService` and `FundFlowController`.
5. Case-sensitive text comparison. MySQL compares strings without regard to letter case (the default collation), PostgreSQL does not. For people this matters most for email. 35 lookups use `where('email', $x)`, and the unique index on `users.email` would allow `A@x.lt` next to `a@x.lt` on PostgreSQL.
6. About 60 other failures, for example `MCPServer` passing a string SQLSTATE code into an `int` parameter, foreign key errors from tests that assume user id 1, and assertions on row order. These are sorted out in the last part of the work.

Configuration: the `central`, `tenant_template` and `tenant` connections in `config/database.php` are hard-coded to the `mariadb` driver. On a PostgreSQL install they must use PostgreSQL too. `tests/MultiConnection/Concerns/SkipsWithoutMySQL.php` skips every multi-connection test unless the driver is MySQL or MariaDB, so all 23 were skipped.

Test environment on PostgreSQL:

- `migrate:fresh` drops all tables in one statement and needs far more locks than the default `max_locks_per_transaction` (64). With several parallel workers it fails with "out of shared memory". 1024 is enough.
- With the default durability settings `migrate:fresh` takes about 50 seconds. With `fsync=off`, `synchronous_commit=off` and `full_page_writes=off` it takes about 9 seconds. These settings are for test databases only.
- A lock wait never times out by default on PostgreSQL, while MySQL gives up after 50 seconds. A test that leaves a second connection with an open transaction can hang a worker forever. `lock_timeout=60s` turns that into a visible failure.
- CI uses `phpunit.ci-optimized.xml` with a 180 second time limit, so the 10 second limit in `phpunit.xml` only matters for local runs.

## Approaches

A. The whole platform in parts, with the PostgreSQL workflow from the first part. It starts as non-blocking. Each later part removes one cause from the list above and adds a guard test for it. When the workflow is green it becomes required. It takes about 7 to 9 pull requests. **Chosen by the owner on 2026-12-22.**

B. The core modules first. The required check would cover only accounts, the ledger, SEPA, payments and compliance, and the other modules would be marked as MySQL only for now. A first usable base would come sooner, but the platform would stay split for a long time. Not chosen, because the owner wants the whole platform and most failures come from shared code, so fixing those fixes every module at once.

Within A, these choices were made during the design. They are the designer's calls, not the owner's, and the builder may revisit them with a reason.

- Identifier columns keep the native `uuid` type on PostgreSQL, the same as on Zelta's MariaDB. Mapping them to `char(36)` like MySQL 8 was considered and dropped, because a PostgreSQL install would then accept values that production refuses. Reads get the MariaDB behaviour instead: a lookup by a value that is not a valid identifier finds nothing and does not fail. This is done at the few shared entry points (the Spatie snapshot and stored event repositories, route model binding for identifier keys, and the identifier lookups the failing tests point to), each checking `Str::isUuid()` before the query. Aggregates that use prefixed ids such as `txn_...` either get a string-keyed snapshot store or real identifiers, decided per aggregate by the builder. Test fixtures that use made-up ids such as `test-account-uuid` get real identifiers.
- The schema parity check compares PostgreSQL with MariaDB 11.4, the database Zelta runs.
- The asset code widening is copied to PostgreSQL only for the width (50 characters). The MySQL and MariaDB branch of `2025_08_14_093523` also made the referencing columns nullable (`MODIFY ... VARCHAR(50)` without `NOT NULL`) and re-added most foreign keys to `assets.code` with `ON DELETE CASCADE`. That looks accidental and is not copied, so PostgreSQL keeps `NOT NULL` and the original delete rules. The allowlist of the parity check records this difference. Whether Zelta's own schema has the same problem is a separate question for the owner.
- The supported PostgreSQL versions are 15 and newer. Version 14 left community support in November 2026. CI tests on version 15, the oldest supported one, so no newer SQL feature slips in. A likely host is a managed service such as Amazon RDS or Aurora for PostgreSQL. The code must not depend on session state, so that a connection pooler such as Amazon RDS Proxy keeps working. Advisory locks, if any are used, are transaction-scoped (`pg_advisory_xact_lock`).
- Email lookups go through one helper (a query scope or a small service) that compares as it does today on MySQL and with `lower(email) = lower(?)` on PostgreSQL. A new `pgsql`-only migration adds a unique index on `lower(email)` to `users`, so case-different duplicates are refused as on MySQL. Existing email values are never rewritten.
- Raw SQL that has to differ per database goes through one small helper class with one method per need (for example the seconds between two timestamps, reading a JSON field, formatting a date as year and month, the connection count). Where the query builder can express the query portably, the builder is used instead and no helper method is added.
- Places that insert and then catch a unique error run the insert in a savepoint, on the model's own connection, so the outer transaction survives on PostgreSQL. A nested `transaction()` call already makes a savepoint. Laravel's `createOrFirst()` and `firstOrCreate()` already do this and can be used where they fit.
- PostgreSQL keeps its default isolation level, READ COMMITTED. The financial code already relies on `lockForUpdate()`, which works the same way under READ COMMITTED. REPEATABLE READ on PostgreSQL would need retry logic for serialization errors everywhere.

## Requirements per part

The order below is the intended order of pull requests. The builder may merge or split parts, but parts 1 and 2 come first.

### Part 1. Workflow, migrations and schema parity

- A new workflow `.github/workflows/postgresql-compat.yml`, modelled on `mariadb-compat.yml`. It runs `tests/Feature` in shards with `bin/pest-batch` and `bin/pest-rest`, plus `tests/Integration`, `tests/MultiConnection` and `tests/Security`, on PostgreSQL 15. It is non-blocking (`continue-on-error`) until part 6.
- The PostgreSQL server in CI runs with `max_locks_per_transaction=1024`, `fsync=off`, `synchronous_commit=off`, `full_page_writes=off` and `lock_timeout=60s`. A GitHub service container cannot pass server flags, so the server is started in a step with `docker run`, or the settings are applied with `ALTER SYSTEM` followed by a container restart. The builder chooses.
- The four failing migrations get a working `pgsql` branch. Editing these old migrations is allowed because the change is inside their `pgsql` branch only, and no PostgreSQL install exists yet.
- New migrations, with a `pgsql` branch only, add what the four silent migrations add on MySQL: the partial unique index for one live IAP subscription per user, and the 50-character code columns with their foreign keys.
- The `central`, `tenant_template` and `tenant` connections take their driver from the environment, defaulting to the current `mariadb`, so a PostgreSQL install sets one variable. The Zelta and demo `.env` files need no change.
- A schema parity check. It migrates a MariaDB 11.4 database and a PostgreSQL database from empty and compares, per table, the column names, nullability, a normalised column type, the unique and plain indexes by their columns, and the foreign keys with their delete rules. Known, explained differences live in an allowlist file with one reason per line. It fails when a migration creates something on one database and not on the other. It runs in the PostgreSQL workflow, which then needs a MariaDB service as well.

### Part 2. Identifier lookups and the savepoint pattern

- The `Str::isUuid()` checks at the shared entry points named under the identifier decision, so a malformed id finds nothing on PostgreSQL, as on MariaDB. A route that looks up a record by an id from the URL answers 404 for a malformed id on every database.
- The aggregates with prefixed ids work on PostgreSQL and on MariaDB, through a string-keyed snapshot store or real identifiers.
- Every catch of a unique or query error in `app/` that carries on afterwards runs the failing statement in a savepoint on the right connection. Models that use `UsesTenantConnection` use their own connection, never the default one.
- `TracingMiddleware` must not hide the request's own error. Writing the trace must not fail the request when the transaction is already broken.
- A guard test scans `app/` for `catch (UniqueConstraintViolationException` and `catch (QueryException` and fails when the `try` block does not start a savepoint, unless the catch rethrows or the file and line are on an allowlist with a reason.

### Part 3. Locks

- The five `lockForUpdate()` aggregate queries are rewritten so that they lock real rows, for example a parent row or the user's row, and then read the aggregate. The rewrite must also close the empty-table case that the IAP code covers today with MySQL gap locks, for example by locking the parent `iap_subscriptions` row or by retrying the insert inside a savepoint when the unique key on `(aggregate_uuid, aggregate_version)` refuses it.
- Multi-connection tests prove, on both MySQL and PostgreSQL, that two concurrent writers for the same IAP aggregate both get recorded with consecutive versions, and that two concurrent waitlist sign-ups get different positions.
- `SkipsWithoutMySQL` accepts PostgreSQL too, so the multi-connection suite runs on both databases. It is renamed to match.
- An audit of all 87 `lockForUpdate()` calls in `app/` (most are in Subscription, Sepa, AgentProtocol, CardIssuance and Account). MySQL and MariaDB under REPEATABLE READ also lock the gap when a locked query finds no row, so "lock, find nothing, then insert" is protected there. PostgreSQL under READ COMMITTED locks nothing in that case. Each call is classified in a short table in the pull request. A call that locks an existing row is safe on both. A call that relies on the gap is fixed by a unique key that refuses the second insert (with the insert in a savepoint), or by locking a parent row that always exists. Every fix in a money flow (the ledger, SEPA, cards, wallet sends and subscriptions) gets a multi-connection test on MySQL and PostgreSQL.

### Part 4. Raw SQL

- The helper class for per-database SQL, with tests for each method on SQLite, MySQL and PostgreSQL.
- All places found under cause 4 use the helper or a portable query. Raw strings use single quotes.
- A guard test fails when `app/` contains `TIMESTAMPDIFF`, `DATE_FORMAT`, `JSON_EXTRACT`, `JSON_UNQUOTE`, `CURDATE`, `ON DUPLICATE KEY`, `SHOW STATUS`, `SHOW INDEX`, `information_schema.processlist`, or a double-quoted string literal inside `DB::raw`, `selectRaw`, `whereRaw`, `orderByRaw` or `havingRaw`, outside the helper class.

### Part 5. Text comparison and the remaining failures

- The email helper and the `pgsql`-only unique index on `lower(email)`. All 35 email lookups and the 10 existing `LOWER(email)` lookups use the helper.
- The builder reviews other places where a person types a value that is compared with stored text (usernames, referral codes, IBANs, asset codes typed by a person) and decides per place whether letter case should matter. Values the system itself writes and reads back, such as statuses and codes from enums, need no change.
- The remaining failures from cause 6 are fixed one by one. A fix in a test is fine when the test, not the code, assumed MySQL.

### Part 6. Required check, docs and site texts

- The PostgreSQL workflow becomes a required check, the same way the MySQL checks are.
- `README.md`, `docs/06-DEVELOPMENT`, `docs/10-OPERATIONS`, `.env.example` and `.env.production.example`, `docker-compose.yml` (an optional PostgreSQL service), the Helm chart under `helm/finaegis/` and `CLAUDE.md` describe how to run FinAegis on PostgreSQL.
- The public site already says that data can be stored in "MySQL, MariaDB or PostgreSQL" (`resources/views/support/faq.blade.php` line 339 and `resources/views/support/guides.blade.php` line 177). Today that is not true. These texts and `resources/views/features/ledger.blade.php` are checked again at the end. The post-phase review runs before this pull request.

## Constraints

- Branch from `origin/main`. One pull request per part. Each pull request keeps the existing MySQL, MariaDB and SQLite checks green.
- Money code follows the project rules: `bcmath` for amounts, `DB::transaction()` with `lockForUpdate()` for balance checks, and no `DB::transaction()` around flows that touch `UsesTenantConnection` models.
- Never run `route:cache` or `config:cache` as part of this work. Nothing in this work is deployed to the servers without the owner's approval.
- Tests that prove concurrency go in `tests/MultiConnection/`.

## Left to the builder

- How the parity check is built (an artisan command, a test, or a script), and the exact normalisation of column types.
- The names and the exact API of the savepoint helper, the per-database SQL helper and the email helper.
- How each aggregate lock is rewritten, within the requirements of part 3.
- How the CI shards are cut, as long as each job stays under the 30 minute limit.
- Whether to also add a `pgsql` schema dump to speed up local runs. It is not required.

## Review focus

These are the risks most likely to hurt a person if they are missed.

1. A lock that relies on MySQL's gap locking and lets two writers insert the same thing on PostgreSQL, in a money flow.
2. A savepoint opened on the default connection while the failing statement runs on the tenant connection, which would leave the tenant transaction broken.
3. A route that looks up a record by an id from the URL and still gives a 500 error for a malformed id on either database.
4. A raw query that returns a different type on PostgreSQL than on MySQL (for example a sum as a string or as a float), where money code then compares or adds it without `bcmath`.
5. A shared change that quietly alters the MySQL result, for example a case-insensitive comparison that becomes case-sensitive on MySQL.
