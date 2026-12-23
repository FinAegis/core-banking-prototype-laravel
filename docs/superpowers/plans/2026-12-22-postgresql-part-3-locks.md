# PostgreSQL Part 3 (Locks) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Two people or two requests that act at the same moment get the same correct result on PostgreSQL as on MySQL and MariaDB.

**Architecture:** Each place that relied on MySQL locking the gap where no row exists now takes a lock that exists on both databases: the row of the parent record, or a cache lock when there is no parent row. The multi-connection test suite runs on both databases and proves it.

**Tech Stack:** Laravel 12, Pest 3, PostgreSQL 15 or later, MariaDB 11.4, MySQL 8.

**Spec:** `docs/superpowers/specs/2026-12-22-postgresql-support-design.md`, part 3.

## Global Constraints

- Zelta stays on MariaDB. The MariaDB workflow stays at zero failures, and no data changes.
- No migration in this part.
- A lock on a cache key wraps the whole transaction, so it is released only after the commit.
- After a lock on a parent row, the next read of the child rows is also a locking read. On MySQL a plain read may still show the state from before the lock.
- An insert whose unique-key error is caught runs in `Savepoint::run()` or `Savepoint::forModel()`.
- Money is calculated with `bcmath` or whole numbers.

## The audit of the locks

There are 81 calls in `app/`, and 10 more places that only mention the method in a comment. The full table goes into the pull request.

| Result | Where | What happens |
|---|---|---|
| Safe on both databases | All calls that lock a row found by its key and stop when it is missing: ledger, wallets, escrow, mandates, SEPA, quotes, ramp sessions, tellers, hosted webhooks | No change |
| Safe through a unique key | Processed webhook events (4), FinCard accounts, reward profiles, Apple and Google subscriptions, idempotency keys | No change; the second insert is refused |
| Relies on the gap | Waitlist position, waitlist deposit, subscription events, hardware wallet signing requests, Bridge deposits without a session, spending limits of MPP, x402 and Visa CLI | Fixed in tasks 2 to 5 |
| Refused, but with a server error | MPP settlement, Virtuals agent sign-up | Fixed in task 5 |

## Review Focus

1. Two requests for the same user start a waitlist deposit at the same moment: only one is saved, and the other gets `ERR_CARDS_002`.
2. Two payments of an agent without a spending limit arrive at the same moment: one limit row is created, and both amounts are counted in it.
3. The cache is not available while a lock is needed: the request fails and nothing is saved.
4. The first event of a subscription has no earlier event to lock: two writers still get versions 1 and 2.
5. The fix makes MySQL wait or deadlock where it did not before: the locks are always taken in the order parent, then child.

---

### Task 1: The multi-connection suite runs on PostgreSQL

**Files:**
- Rename: `tests/MultiConnection/Concerns/SkipsWithoutMySQL.php` to `RequiresDatabaseServer.php`
- Modify: `tests/MultiConnection/Concerns/TruncatesAllConnections.php`, `tests/MultiConnection/MultiConnectionTestCase.php`
- Move: the two race tests of `tests/Feature/Sepa/CustomerScreeningTest.php` and the three of `tests/Feature/Subscription/VerifyRaceTest.php` that need a second writer, to `tests/MultiConnection/Sepa/` and `tests/MultiConnection/Subscription/`

**Interfaces:**
- Produces: `skipIfDatabaseServerUnavailable(): void`; `setLockWait(string $connection, int $seconds): void`, which sets `innodb_lock_wait_timeout` or `lock_timeout`; `onSecondConnection(Closure $write): mixed`, which runs a write on a separate session and commits it.

- [ ] Accept the driver `pgsql`. Run the suite on PostgreSQL. Expected: it runs, and the failures show what still assumes MySQL.
- [ ] Empty the tables with `TRUNCATE … RESTART IDENTITY CASCADE` on PostgreSQL. Expected: all existing multi-connection tests pass on both databases.
- [ ] Move the five race tests and let the competing row come from the second connection. Expected: they pass on both databases.
- [ ] Commit.

### Task 2: Subscription events and hardware wallet requests

**Files:**
- Modify: `app/Domain/Subscription/Iap/IapSubscriptionService.php` (`appendEvent`), `app/Domain/Wallet/Services/HardwareWallet/HardwareWalletManager.php` (`createSigningRequest`)
- Test: `tests/MultiConnection/Subscription/IapEventVersionTest.php`, `tests/MultiConnection/Wallet/SigningRequestLimitTest.php`

- [ ] Write the test `it('gives two writers of one subscription consecutive event versions')`: while the first writer has an open transaction, the second one waits; afterwards the versions are 1 and 2. Expected on PostgreSQL before the fix: an error about `FOR UPDATE` with an aggregate.
- [ ] Lock the `iap_subscriptions` row first. Then read the highest version from the newest event with a locking read, not with `max()`. Expected: pass on both.
- [ ] Write the test `it('does not go over the limit of open signing requests when two arrive at once')`, with the limit 1. Lock the row of the user first, then count the identifiers that a locking read returns. Expected: one request saved, one refused, on both.
- [ ] Commit.

### Task 3: The card waitlist

**Files:**
- Modify: `app/Http/Controllers/Api/V1/CardWaitlistController.php`, `app/Domain/CardIssuance/Services/WaitlistDepositService.php`
- Test: `tests/MultiConnection/CardIssuance/WaitlistRaceTest.php`

- [ ] Write the test `it('gives two people who join at once different positions')`. There is no parent row, so the code takes the cache lock `card-waitlist:position` for at most 5 seconds and reads the highest position inside it. Expected: positions 1 and 2 on both.
- [ ] Write the test `it('saves one active deposit when a user starts two at once')`. Lock the row of the user before the check. Expected: one row, and the second answer is `ERR_CARDS_002`, on both.
- [ ] Commit.

### Task 4: Bridge deposits without a session

**Files:**
- Modify: `app/Http/Controllers/Api/V1/BridgeWebhookController.php` (`dispatchRampEvent`, `createRetroactiveSession`)
- Test: `tests/MultiConnection/Ramp/BridgeRetroactiveSessionTest.php`

- [ ] Write the test `it('creates one session when two events of one deposit arrive at once')`. Lock the `bridge_customers` row, look for the session again, and create it only when it is still missing; otherwise update the one that was found. Expected: one session on both.
- [ ] Commit.

### Task 5: Spending limits, MPP settlement and agent sign-up

**Files:**
- Modify: `MppClientService.php`, `X402ClientService.php`, `VisaCliSpendingLimitService.php`, `VisaCliPaymentService.php`, `MppSettlementService.php`, `AgentOnboardingService.php`
- Test: `tests/MultiConnection/MachinePay/SpendingLimitRaceTest.php`, `tests/Feature/Security/MachinePaySettlementIntegrityTest.php`

- [ ] Write one test per limit service: `it('creates one limit and counts both payments when an agent pays twice at once')`. The unique keys do not cover a limit without an owner, so the code takes the cache lock `spending-limit:{service}:{agent}:{owner}` around the transaction. Expected: one row with both amounts, on both.
- [ ] Write the test `it('answers a repeated settlement with the first receipt')`, where the competing row appears between the check and the insert. Catch the unique-key error outside the transaction and read the row again: a settled one gives its receipt, any other is refused as already in progress. The payment rail is called once. Expected: pass on both.
- [ ] The second sign-up of the same agent gets the existing message "is already registered" instead of a server error. Expected: pass on both.
- [ ] Commit.

### Task 6: Guard, notes and the pull request

- [ ] Add `tests/Unit/Architecture/AggregateLocksTest.php`: it fails when `lockForUpdate()` is followed in the same statement by `max`, `min`, `sum`, `avg` or `count`. Prove it with a bad example inside the test.
- [ ] Run the whole suite on PostgreSQL and MariaDB. Expected: MariaDB has zero failures, PostgreSQL has fewer than 83 and no new ones.
- [ ] Add the CHANGELOG entry and the audit table to the pull request. One fresh reviewer reads the whole branch. Nothing is deployed.
