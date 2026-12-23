# PostgreSQL Part 4 (Raw SQL) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every query that FinAegis writes by hand gives the same answer on PostgreSQL, MariaDB, MySQL and SQLite.

**Architecture:** Most places become ordinary query builder calls or standard SQL. The few expressions that have no common form live in one small class, `App\Infrastructure\Database\Sql`. A guard test keeps database-specific SQL out of the rest of `app/`.

**Tech Stack:** Laravel 12, Pest 3, PostgreSQL 15 or later, MariaDB 11.4, MySQL 8, SQLite.

**Spec:** `docs/superpowers/specs/2026-12-22-postgresql-support-design.md`, part 4.

## Global Constraints

- Zelta stays on MariaDB. The MariaDB workflow stays at zero failures, and no data changes.
- No migration in this part.
- A query keeps its result on MySQL and MariaDB. Where the old result was wrong, the pull request says so.
- The class decides by the driver of the connection (`getDriverName()`), never by the name in `config('database.default')`. The driver can be `mariadb`, and the old check for `mysql` misses it.
- Column names and formats given to the class are fixed text in the code. Values from a request are always bound.
- Money is calculated with `bcmath` or whole numbers.

## What was found

40 tests still fail on PostgreSQL after part 3. 25 of them belong here. The other 15 are about letter case, types and test assumptions, and belong to part 5.

| Cause | Places | Failing tests |
|---|---|---|
| Text in double quotes, which PostgreSQL reads as a column name | `FundFlowController`, `TransactionStatusController`, `BatchProcessingController`, `OrderRepository`, `SettlementService`, `MultiCustodianTransferService`, `RefundProcessingService`, agent `RegulatoryReportingService` | 15 |
| `JSON_EXTRACT` | `TransactionReversalController`, `PaymentInitiationController`, `PortfolioSnapshotResource`, agent `RegulatoryReportingService` | 6 |
| `HAVING` with the alias of a column | compliance `RegulatoryReportingService` | 3 |
| `ON DUPLICATE KEY UPDATE` | `TurnoverRepository` | 1 |
| Time between two moments (`TIMESTAMPDIFF`) | `WorkflowMonitoringController`, `TransactionStatusController`, `SettlementService`, `MultiCustodianTransferService`, `RefundProcessingService` | hidden behind the first cause, or not tested |
| Grouping by minute, hour, day, week or month (`DATE_FORMAT`, `strftime`) | `EventStoreService`, `AccountGrowthChart`, `RecentTransactionsChart` | not tested |
| Today's date (`CURDATE`) | `PerformanceReportService` | not tested |
| Number of open connections (`SHOW STATUS`, `information_schema.processlist`) | `DynamicRateLimitService`, `PrometheusExporter` | the error is caught, and a made-up number is used |

The two admin charts choose their SQL by the connection name `mysql`. With the connection name `mariadb` they use the SQLite form and fail. This is fixed here as well.

## Review Focus

1. An amount or a count comes back as text, a float or a whole number depending on the database: the page shows the same value on all of them.
2. The JSON key is missing, or holds `null`: it counts as "not there" on every database.
3. An unfinished settlement has no end time: it is left out of the average, and an empty table gives 0, not an error.
4. Two bookings for the same account and day arrive at once: the turnover row counts both.
5. A user without the right to see the connection list of the database: the metric says 0 and the rate limit stays as it is today.

---

### Task 1: The class for database-specific SQL

**Files:**
- Create: `app/Infrastructure/Database/Sql.php`
- Test: `tests/Feature/Database/SqlTest.php`

**Interfaces:**
- Produces:
  - `Sql::secondsBetween(string $from, string $to, ?Connection $connection = null): string`, whole seconds, cut toward zero as `TIMESTAMPDIFF` does
  - `Sql::period(string $column, string $unit, ?Connection $connection = null): string`, `$unit` is `minute` (`2026-12-22 14:05`), `hour` (`14:00`), `day` (`2026-12-22`), `week` (`2026-51`, Monday first) or `month` (`2026-12`)
  - `Sql::jsonNumber(string $column, string $path, ?Connection $connection = null): string`, `$path` such as `summary.total_amount`, null when the key is missing
  - `Sql::openConnections(?Connection $connection = null): ?int`, null when the database does not tell

- [ ] **Step 1: Write the failing tests.** `it gives the seconds between two moments` (90 for 12:00:00 to 12:01:30, null for a missing end), `it groups a moment by minute, hour, day, week and month` (the values above, plus 2027-01-01, so that a year change is covered), `it reads a number from JSON` (`12.5`, a missing key, a `null`), `it refuses an unknown unit` (`InvalidArgumentException`), `it counts the open connections` (at least 1 on a server, null on SQLite).
- [ ] **Step 2: Run them on SQLite, MariaDB and PostgreSQL.** Expected: FAIL, class not found.
- [ ] **Step 3: Implement the class.** `match` on the driver, with `mysql` and `mariadb` in one arm. An unknown driver throws.
- [ ] **Step 4: Run them on all three.** Expected: PASS.
- [ ] **Step 5: Commit.**

### Task 2: Text in single quotes

**Files:**
- Modify: `app/Http/Controllers/FundFlowController.php`, `TransactionStatusController.php`, `BatchProcessingController.php`, `app/Domain/Exchange/Repositories/OrderRepository.php`, `app/Domain/Custodian/Services/{SettlementService,MultiCustodianTransferService}.php`, `app/Domain/Cgo/Services/RefundProcessingService.php`
- Test: `tests/Feature/Database/StatisticsQueriesTest.php`

**Interfaces:**
- Consumes: `Sql::secondsBetween()`

- [ ] **Step 1: Write the failing tests** for the statistics that no test covers: batch jobs, orders and refunds. Each saves two finished rows and one failed row and expects those exact counts. Refunds also expect the average hours.
- [ ] **Step 2: Run them, `FundFlowControllerTest`, `TransactionStatusTrackingTest`, `SettlementServiceTest` and `MultiCustodianTransferServiceTest` on PostgreSQL.** Expected: FAIL with `column "completed" does not exist` or `column "deposit" does not exist`.
- [ ] **Step 3: Use single quotes and `Sql::secondsBetween()`.** The separate SQLite and MySQL queries become one query.
- [ ] **Step 4: Run the same tests on MariaDB, PostgreSQL and SQLite.** Expected: PASS.
- [ ] **Step 5: Commit.**

### Task 3: JSON and HAVING

**Files:**
- Modify: `app/Http/Controllers/Api/TransactionReversalController.php:265,346`, `app/Http/Controllers/Api/BIAN/PaymentInitiationController.php:584`, `app/Filament/Admin/Resources/PortfolioSnapshotResource.php:95`, `app/Domain/AgentProtocol/Services/RegulatoryReportingService.php:486,498`, `app/Domain/Compliance/Services/RegulatoryReportingService.php:236`
- Test: `tests/Feature/Database/JsonQueriesTest.php`

**Interfaces:**
- Consumes: `Sql::jsonNumber()`

- [ ] **Step 1: Write the failing tests.** `it sorts portfolio snapshots by their value as a number` (9, 100 and 20 give 9, 20, 100) and `it treats a reversal reason of null as no reason`.
- [ ] **Step 2: Run them, `Ghsa385wRestReadsTest`, both `PaymentInitiationControllerTest` files, `AgentComplianceTest`, `EnhancedSarFraudCasesTest` and the compliance `RegulatoryReporting` tests on PostgreSQL.** Expected: FAIL with `json_extract` or `transaction_count`.
- [ ] **Step 3: Use Laravel's arrow form** (`whereNotNull('metadata->reversal_reason')`, `orWhere('event_properties->to_uuid', …)`), `Sql::jsonNumber()` for sums and sorting, and `havingRaw('count(*) > ?', [10])`. The sort direction is limited to `asc` and `desc`.
- [ ] **Step 4: Run the same tests on MariaDB, PostgreSQL and SQLite.** Expected: PASS.
- [ ] **Step 5: Commit.**

### Task 4: Turnover, charts and monitoring

**Files:**
- Modify: `app/Domain/Account/Repositories/TurnoverRepository.php:37`, `app/Domain/Monitoring/Services/{EventStoreService,PrometheusExporter}.php`, `app/Domain/Performance/Services/PerformanceReportService.php:133`, `app/Services/DynamicRateLimitService.php:206`, `app/Http/Controllers/Api/WorkflowMonitoringController.php:653-700`, `app/Filament/Admin/Resources/AccountResource/Widgets/{AccountGrowthChart,RecentTransactionsChart}.php`
- Test: `tests/Feature/Database/MonitoringQueriesTest.php`, `tests/MultiConnection/Account/TurnoverRaceTest.php`

**Interfaces:**
- Consumes: `Sql::period()`, `Sql::secondsBetween()`, `Sql::openConnections()`

- [ ] **Step 1: Write the failing tests.** Turnover: two bookings of 100 and -30 on one day give count 2, amount 70, credit 100, debit 30, also when the second comes from another session. Charts: each period shows a row that was saved today. Monitoring: event throughput by minute, today's metrics, slow workflows and the average duration by status.
- [ ] **Step 2: Run them on MariaDB and PostgreSQL.** Expected on PostgreSQL: FAIL. Expected on MariaDB with the `mariadb` connection name: the chart tests FAIL.
- [ ] **Step 3: Implement.** Turnover: Laravel's `upsert()` cannot add to the stored value for a new row and an old row alike, so the row is created with zeros by `insertOrIgnore()` and then raised by one `UPDATE` with `count + 1`. Today: a bound date range instead of `CURDATE()`.
- [ ] **Step 4: Run the same tests and `LedgerPostingServiceTest` on MariaDB, PostgreSQL and SQLite.** Expected: PASS.
- [ ] **Step 5: Commit.**

### Task 5: The guard test

**Files:**
- Create: `tests/Unit/Architecture/PortableSqlTest.php`

- [ ] **Step 1: Write the test.** It reads the PHP code of `app/`, not the comments. It fails for the words listed in the spec, for `strftime` and `JULIANDAY`, and for text in double quotes inside a raw query, everywhere except `Sql.php`. A second test gives it one bad example of each kind and expects it to be found.
- [ ] **Step 2: Run it against the code before task 2** (`git stash` is not allowed, use a worktree of the base commit). Expected: it finds every place in the table above.
- [ ] **Step 3: Run it on the branch.** Expected: PASS.
- [ ] **Step 4: Commit.**

### Task 6: Finish

- [ ] All related tests on MariaDB and PostgreSQL, the whole unit suite on SQLite, PHPStan, code style.
- [ ] Changelog entry, one fresh reviewer over the whole branch, fixes with tests first.
- [ ] Pull request. Expected in CI: 15 PostgreSQL failures or fewer, no new ones, and none on MySQL, MariaDB and SQLite. Merge. Nothing is deployed.
