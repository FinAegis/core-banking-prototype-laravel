# PostgreSQL Part 2, Identifiers and Savepoints: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task by task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** On PostgreSQL, a lookup by a malformed identifier finds nothing, and a caught database error no longer breaks the rest of the transaction.

**Architecture:** Two small classes in `app/Infrastructure/Database/` that act only when the driver is `pgsql`. A query grammar compares identifier columns as text when the value is not a UUID. A `Savepoint` helper runs a statement in a savepoint when a transaction is open. Tracing stops replacing the request's own error.

**Tech Stack:** PHP 8.4, Laravel 12 (`Connection::resolverFor`), Pest, PostgreSQL 15, MariaDB 11.4.

**Spec:** `docs/superpowers/specs/2026-12-22-postgresql-support-design.md`, "Part 2".

## Change from the design

The design put a `Str::isUuid()` check at each shared entry point. There are about 100 lookups in controllers and tools and 11 snapshot stores. A throwaway spike on 2026-12-22 tried one rule in the PostgreSQL query grammar instead. Of 241 tests in 13 affected classes, only 2 still failed, because the test itself stores an invalid identifier. In 8 more classes 3 tests still failed, each with an identifier made of digits only, which Task 1 covers. Some of those classes hit the time limit, so the spike did not finish them. The rule never runs on MySQL, MariaDB or SQLite, so Zelta's queries stay exactly as they are.

## Global Constraints

- On MySQL, MariaDB and SQLite no query and no transaction boundary changes. `Savepoint::run()` calls the closure directly there.
- The MariaDB workflow stays at zero failures.
- Every new class has a test that failed first.
- PostgreSQL 15 is the oldest supported version.

## Review Focus

1. An index that stops being used. An ordinary lookup by a valid UUID, or by a number on a `bigint` key, must compile to the same SQL as before.
2. A savepoint on the wrong connection. Models with `UsesTenantConnection` must use their own connection.
3. A catch that hides a different error. On PostgreSQL the duplicate error code is 23505, not 23000.
4. A trace failure that replaces the request's error, or a request that fails only because the trace could not be stored.
5. A new catch added later without a savepoint. The guard test must name its file and line.

---

### Task 1: Identifier lookups on PostgreSQL

**Files:**
- Create: `app/Infrastructure/Database/PostgresConnection.php`, `app/Infrastructure/Database/PostgresQueryGrammar.php`
- Modify: `app/Providers/AppServiceProvider.php` (`register()`)
- Test: `tests/Unit/Infrastructure/Database/PostgresQueryGrammarTest.php`, `tests/Feature/Database/PostgresqlIdentifierLookupTest.php`

**Interfaces:**
- Produces: `PostgresConnection extends Illuminate\Database\PostgresConnection`, returned for the `pgsql` driver through `Connection::resolverFor()`; `PostgresConnection::isUuidColumn(string $table, string $column): bool`, remembered per connection.

- [ ] **Step 1: Failing unit tests** of the compiled SQL, for `=`, `!=`, `<>`, `whereIn` and `whereNotIn`:
  - `where('uuid', 'wallet_1')` gives `"uuid"::text = ?`
  - `where('t.aggregate_uuid', 'txn_1')` gives `"t"."aggregate_uuid"::text = ?`
  - `whereIn('id', [<uuid>, 'abc'])` gives `"id"::text in (?, ?)`
  - a valid UUID, an integer, `where('email', 'x')` and `where('id', '5')` on a `bigint` column give the unchanged SQL
- [ ] **Step 2: Failing database tests** (skipped on other drivers): `find('abc')`, `find('99999')` and `whereKey(['abc'])` on `KycDocument` and `MobileDevice` return nothing; `User::find('1')` still finds the user; a lock and an update with a malformed id change nothing.
- [ ] **Step 3: Implement.** The rule applies to a string value that is not a UUID, on a column whose name is or ends with `uuid` or `id`. A value of digits only is compared as text only when `isUuidColumn()` says so, which asks the catalogue once per table and column.
- [ ] **Step 4:** Run both files on PostgreSQL and SQLite. Fix `StablecoinGraphQLTest`, which stores `pool-0` as an identifier.
- [ ] **Step 5: Commit** `feat(db): malformed identifiers find nothing on PostgreSQL`.

### Task 2: The savepoint helper

**Files:**
- Create: `app/Infrastructure/Database/Savepoint.php`
- Test: `tests/Feature/Database/SavepointTest.php`

**Interfaces:**
- Produces: `Savepoint::run(Connection $connection, Closure $statement): mixed`

- [ ] **Step 1: Failing tests:** inside a transaction on PostgreSQL a caught duplicate leaves the transaction usable; the return value and the exception pass through; without an open transaction, and on every other driver, no `SAVEPOINT` is sent (`transactionLevel()` inside the closure is unchanged).
- [ ] **Step 2: Implement:** `$connection->transaction($statement)` when the driver is `pgsql` and `transactionLevel() > 0`, otherwise `$statement()`.
- [ ] **Step 3: Commit** `feat(db): savepoint helper for caught errors on PostgreSQL`.

### Task 3: Use it at every catch that carries on

**Files:** the catches that are not inside a transaction of their own:
- Cards: `LepoWithdrawalPipeline`, `LepoDepositMatcher`, `LepoTopUps`, `LepoCardOnboarding`, `CardStaffFreeze`, `AdvanceLepoTopUps`
- SEPA: `SepaApprovals`, `SepaInboundHandler`, `IbanAllocator` (2), `SepaExceptionQueue`, `SanctionsReports`, `SepaPaymentService`, `SepaReconciliationService`, `RussiaMeasures`, `CustomerScreening`, `FinventiDirectDebitDebits`, `FinventiSwiftPayments`, `FinventiReceivedCredits`, `FinventiDirectDebitCollections` (2), `FinventiAccountRegistry`
- Other: `ConfirmEmailChangeController`, `CustodianWebhookController`, `ProjectorHealthService` (2), `PrivyAddressRegistrar`, `PrivyAccountLinker`, `IapSubscriptionService` (the receipt insert)
- Test: `tests/Unit/Architecture/CaughtDatabaseErrorsTest.php`

- [ ] **Step 1: Failing guard test.** It scans `app/` for catches of `UniqueConstraintViolationException`, `QueryException` and `PDOException`. The `try` block must hold `Savepoint::run(`, `->transaction(`, `DB::transaction(`, `firstOrCreate(`, `updateOrCreate(` or `createOrFirst(`. Otherwise the file and method must be on the test's list with a reason. `LedgerPostingService` is on it, because it always rethrows. A second test feeds the scanner a bad example and expects a finding.
- [ ] **Step 2:** Wrap only the failing statement at each place, on the model's own connection. In `CustodianWebhookController` only the insert goes in, not the job dispatch.
- [ ] **Step 3:** Run the SEPA, card, Privy and subscription tests on PostgreSQL and MariaDB.
- [ ] **Step 4: Commit** `fix(db): caught duplicates keep the transaction usable on PostgreSQL`.

### Task 4: Duplicate errors by type, not by MySQL code

**Files:** `CustodianWebhookController`, `HeliusTransactionProcessor`, `EvmTransactionProcessor`, `IapSubscriptionService::isDuplicateKeyError()`, `app/Domain/AI/MCP/MCPServer.php:76`

- [ ] **Step 1: Failing tests:** a `UniqueConstraintViolationException` with SQLSTATE 23505 counts as a duplicate in each; `MCPServer` answers code 500 when the exception's code is text.
- [ ] **Step 2: Implement:** `$e instanceof UniqueConstraintViolationException` is added next to the existing code check, which stays, so nothing changes on MySQL.
- [ ] **Step 3: Commit** `fix(db): recognise duplicate errors on PostgreSQL`.

### Task 5: Tracing never replaces the request's error

**Files:** `app/Http/Middleware/TracingMiddleware.php`; test in `tests/Feature/Http/Middleware/TracingMiddlewareTest.php`

- [ ] **Step 1: Failing tests:** when a tracing call throws, a successful request still gets its own response, and a failed request still throws its own exception; the tracing failure is logged with its class only, without the request's input.
- [ ] **Step 2: Implement:** every call to `TracingService` goes through one private method that catches `Throwable` and logs a warning.
- [ ] **Step 3: Commit** `fix(monitoring): a tracing failure does not fail the request`.

## Finishing

- Style, PHPStan and the SQLite unit folders. The MariaDB workflow stays at zero failures.
- The PostgreSQL workflow must show clearly fewer than 190 failures. Every class that still fails is assigned to part 3, 4, 5 or 6 in the pull request.
- One fresh reviewer reads the branch, then the changelog is updated and the change is merged after green CI.
