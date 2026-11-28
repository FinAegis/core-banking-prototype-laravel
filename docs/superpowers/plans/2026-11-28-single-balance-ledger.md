# Single Balance Ledger Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every change to a custodial balance goes through one service. The service records it on the account's own event stream (the 2024 Larabank design: the aggregate is the truth), and in the same tenant transaction it updates the `account_balances` projection, writes the history and records the posting reference exactly once.

**Architecture:**
- **One authority, the one the project was built on:** `Account\Aggregates\AssetTransactionAggregate` (one event stream per account in the tenant `transactions` table) decides "is there enough money". `account_balances` is its projection, as `AccountProjector` intended. Today four other writers bypass it (Findings), so the stream and the row drift. After this work every writer goes through `LedgerPostingService`, which goes through the aggregate.
- **Concurrency is the event store's:** spatie checks the aggregate version before it persists, and `(aggregate_uuid, aggregate_version)` is unique. Two debits racing on one account cannot both persist; the loser's transaction rolls back and the service retries it on fresh aggregates.
- **One idempotency key:** a posting carries a caller-chosen reference that is unique in `ledger_postings`, so a retried activity books nothing twice. The events of the posting carry the same reference in their metadata.
- **Atomic:** the aggregate events of all legs, the posting row, the projection (`CreditAccount`/`DebitAccount`, which claim the stored event) and the history rows commit in one transaction on the tenant connection. The handlers (the queued `AccountProjector`, the snapshot reactor) run after the commit; the projector finds the claim and changes nothing.
- **Other event-sourced records stay records:** `Asset\AssetTransferAggregate` and `Asset\AssetTransactionAggregate` (central `stored_events`) keep recording what happened, but their projectors stop moving money. A transfer is then never marked completed without its money having moved, and a replay cannot move money late.

**Tech Stack:** Laravel 12, PHP 8.4, spatie/laravel-event-sourcing 7.15, durable-workflow, Pest, PHPStan level 8, MariaDB 11.4 / MySQL 8 (tenant connection via `UsesTenantConnection`).

**Spec:** none separate. The design is the "Findings" and "Design decisions" sections below, written from the 2026-11-28 code map and revised the same day after the owner pointed out that the account event sourcing was built for exactly this. Rulings made during execution are provisional and go to the owner in the final report.

## Findings (code map, 2026-11-28, main at dca2141b)

| # | Path | Balance truth used for the check | What writes `account_balances` | Known failure |
|---|---|---|---|---|
| 1 | `Account\Aggregates\AssetTransactionAggregate` (`AssetBalanceAdded/Subtracted`, tenant `transactions`). Used by Wallet deposit, withdraw and transfer workflows, `WalletService`, `custodian:sync-balances`, `POST /api/transfers` and `/api/v2/transfers` (live on zelta.app, no flag) | aggregate `$balances` state | `AccountProjector` (queued) through `CreditAccount`/`DebitAccount` | The aggregate and the row drift. A projection that finds too little money fails, but the event stays stored. |
| 2 | USD `TransactionAggregate` (`MoneyAdded/Subtracted`, same `transactions` stream) via `AccountService`, behind `direct_funding_enabled` | aggregate `$balance` (Money events only) | nothing | A USD deposit never reaches `account_balances`. |
| 3 | `Asset\Aggregates\AssetTransactionAggregate` (`AssetTransactionCreated`, central `stored_events`): non-USD REST deposit and withdraw, MCP tools, behind `direct_funding_enabled` | unlocked pre-read | `AssetTransactionProjector` (sync) | A debit that finds too little money is logged and reported as success. |
| 4 | `Asset\Aggregates\AssetTransferAggregate` (central `stored_events`): batches, conversions, GCU buy and sell, GraphQL `initiateAssetTransfer` | unlocked pre-read | `AssetTransferProjector` (sync) | Completed is stored before the money moves (flaw 1 in memory). Batch and conversion money bypasses path 1 (flaw 2). |
| 5 | `AccountCreditService` (HyperSwitch webhook, Stripe, Paysera, Open Banking deposits) | n/a | direct locked increment, no history | No history row, so nothing can reconcile it. |
| 6 | `Payment\...\DebitAccountActivity` (bank withdrawal), behind `direct_funding_enabled` | read-modify-write | direct, **no lock, no transaction** | Lost update under concurrency. |

- **Replay:** `event:replay` reads `stored_events`, and no balance projector resets its claims. Replaying paths 3 and 4 would apply every unclaimed event, which includes transfers that failed earlier, so money would move late.
- **Production (zelta.app defaults):** only path 1 runs, through the transfer endpoints. No live path funds the path 1 aggregate, so those transfers most likely fail with `NotEnoughFunds` today. **Task 0 confirms this before anything ships.**

## Design decisions (revised 2026-11-28: the account event stream is the truth)

1. **Truth is the account aggregate.** `Account\AssetTransactionAggregate::getBalance()` decides every debit. `account_balances` is its projection and is never the basis for a decision. The service checks the balance itself before it calls `debit()`, so `debit()`'s own refusal (which persists `AccountLimitHit` mid-transaction) is never reached inside a posting. After a refused posting rolls back, the service records `AccountLimitHit` on the source aggregate on its own, as `debit()` does today.
2. **Optimistic concurrency, retried.** A `CouldNotPersistAggregate` (the version moved) or a deadlock rolls the whole posting back. The service retries up to 5 times and retrieves the aggregates again each time.
3. **Atomic on the tenant connection.** The `transactions` events, the posting row, the `account_balances` change and the history rows commit together on `AccountBalance::query()->getConnection()`. The service asserts that the `Transaction` stored-event model uses the same connection. No caller wraps a posting in a default-connection `DB::transaction()` (the multi-connection deadlock rule in CLAUDE.md).
4. **Records after money.** Activities post first and then persist their own record (an `Asset\AssetTransferAggregate`, a batch item). On retry the activity finds the posting by reference (no new movement) and completes the record if it is missing. A stored "completed" record can then only exist for money that moved.
5. **Projectors of the central Asset events become balance-neutral.** `AssetTransferProjector` and `AssetTransactionProjector` stop changing `account_balances` and stop writing history. `AccountProjector` stays the projector of `AssetBalanceAdded`/`AssetBalanceSubtracted`; its claim makes the queued delivery and any replay a no-op.
6. **One balance per asset in one stream.** The legacy USD `TransactionAggregate` (`MoneyAdded`/`MoneySubtracted`) shares the stream. `AssetTransactionAggregate` applies those legacy events as USD, so the stream has one USD balance. New USD movements are asset events.
7. **Aligning old data once.** Rows written outside the aggregate (`AccountCreditService`, Open Banking, the demo services) are unknown to the stream. `ledger:align-balances` records one `AssetBalanceAligned` event (signed difference, posting reference `align:{account}:{asset}:{n}`) per row whose aggregate balance differs. The aggregate applies it; the projector ignores it, because the row already holds the money. It is a dry run unless `--apply`. `ledger:verify-balances` then checks aggregate against row every day.

## Global Constraints

- Money is integer minor units in the asset's `precision`; conversions go through `DecimalString`/bcmath. Never `(float)` for money.
- Do not wrap flows that touch `UsesTenantConnection` models in `DB::transaction()` on the default connection; use the tenant connection's own transaction, and add a `tests/MultiConnection/` regression test for the service.
- Retrieve and persist aggregates in one fixed order (account uuid) and lock balance rows in the same order (then asset code) to avoid deadlocks; retry the posting up to 5 times on `CouldNotPersistAggregate` or a deadlock.
- UUIDs written to MariaDB are RFC 4122 v4 (`Str::uuid()`, or the `transferId()` derivation pattern).
- Activities retry forever by default (`$tries = PHP_INT_MAX`): refusals the caller should not retry (insufficient funds, frozen account, conflicting reference) throw an exception implementing `Workflow\Exceptions\NonRetryableExceptionContract`.
- Every new table exists in both the central migrations and `database/migrations/tenant/`, like `applied_stored_events`.
- No route, response shape or workflow signature that a client or another domain calls changes, except where a task says so.
- PHPStan level 8 clean, php-cs-fixer and PHPCS v4 clean; Pest with `--default-time-limit=300`.
- Do not enable `ledger.batch_processing_enabled`, `ledger.direct_funding_enabled`, trading or the Basket module anywhere in production config as part of this work.

## Review Focus

1. **Two retries racing on one reference:** two workers post the same reference at the same moment. Exactly one moves money, and the other returns the existing posting.
2. **Same reference, different legs** (a bug in a caller's id derivation): this must throw a conflict, not return the first posting as if it were the second.
3. **A transfer where source and destination are the same account and asset:** refused, not booked as a no-op posting.
4. **Crash between the posting commit and the aggregate persist:** the retry completes the record, moves no money and writes no second history row.
5. **`event:replay` of the three projectors after this change:** no balance moves and no history row is written.
6. **Two different references debiting one account at the same moment** for more than it holds together: the version check lets only one persist, the other is retried on the fresh aggregate and refused.

Each line has a test in the task that owns the code.

---

### Task 0: Read-only production baseline (operator step, owner approval needed for server access)

**Files:** none. The result goes in the ledger as a `Ruling:` input.

- [ ] **Step 1:** With temporary sudo granted by the owner, run read-only queries on zelta.app:
  - `SELECT COUNT(*), SUM(balance <> 0) FROM account_balances`
  - `SELECT event_class, COUNT(*) FROM transactions GROUP BY 1`
  - `SELECT event_class, COUNT(*) FROM stored_events WHERE event_class LIKE '%AssetTransfer%' OR event_class LIKE '%AssetTransactionCreated%' GROUP BY 1`

  Expected: small or zero counts. Ledger the numbers.
- [ ] **Step 2:** If any row has a non-zero balance, ledger which user owns it (for example the pilot or reviewer accounts). Path 1 transfers that fail today could start succeeding after Task 3, and the owner must know that before deploy.

### Task 1: `LedgerPostingService` on the account aggregate, and the postings table

**Files:**
- Create: `app/Domain/Account/Ledger/LedgerPostingService.php`, `PostingRequest.php`, `PostingLeg.php`, `Posting.php`, `Exceptions/InsufficientFunds.php`, `Exceptions/PostingConflict.php`, `Exceptions/PostingRefused.php`
- Create: `app/Domain/Account/Ledger/Models/LedgerPosting.php` (`UsesTenantConnection`)
- Create: `app/Domain/Account/Events/AssetBalanceAligned.php`
- Modify: `app/Domain/Account/Aggregates/AssetTransactionAggregate.php` (reference in event metadata, `align()`, legacy Money events as USD, a public `persistForPosting()` that returns the stored events without running handlers)
- Create: `database/migrations/2026_11_28_100000_create_ledger_postings_table.php`, `database/migrations/tenant/0001_01_01_000019_create_tenant_ledger_postings_table.php`
- Test: `tests/Feature/Ledger/LedgerPostingServiceTest.php`, `tests/MultiConnection/Account/LedgerPostingServiceMultiConnectionTest.php`

**Interfaces (Produces):**
- `final readonly class PostingLeg(string $accountUuid, string $assetCode, int $delta, string $historyType, string $description, ?string $relatedAccountUuid = null, ?string $subtype = null)`: `$delta` is signed minor units and is never 0. `$historyType` is one of `deposit`, `withdrawal`, `transfer_in`, `transfer_out`, `align`.
- `final readonly class PostingRequest(string $reference, string $kind, array $legs, array $metadata = [])`: `$reference` has at most 100 characters. `$kind` is one of `deposit`, `withdrawal`, `transfer`, `conversion`, `align`. `$legs` is `list<PostingLeg>` with 1 to 2 entries.
- `final readonly class Posting(string $uuid, string $reference, string $kind, bool $alreadyPosted)`
- `LedgerPostingService::post(PostingRequest $request): Posting`
- `LedgerPostingService::find(string $reference): ?Posting`
- `InsufficientFunds` and `PostingRefused` extend `Workflow\Exceptions\NonRetryableException`. `PostingConflict` extends `LogicException` and implements `NonRetryableExceptionContract`. `InsufficientFunds` carries `assetCode` and the available amount in minor units.

**Table** `ledger_postings`: `id`, `uuid` unique, `reference` string(100) unique, `kind` string(20), `fingerprint` char(64), `legs` json (the legs as posted), `metadata` json nullable, `created_at`. The legs live in the events; the json copy is for reading without the event store.

**Behaviour:** one transaction on the tenant connection, retried up to 5 times on `CouldNotPersistAggregate` or a deadlock:
1. Validate before anything is written, and refuse with `PostingRefused` when a leg's account is missing or frozen, two legs name the same account and asset, a delta is 0, or a `transfer`/`conversion` posting does not have 2 legs.
2. Insert the posting row with `insertOrIgnore` on `reference`. If the row already exists, compare the `fingerprint` (sha256 of `kind` plus the legs sorted by account and asset, as `account|asset|delta`). Equal returns `Posting(alreadyPosted: true)`; different throws `PostingConflict`.
3. Retrieve each account's `AssetTransactionAggregate` in uuid order. For every negative leg, if `getBalance(asset) + delta < 0` throw `InsufficientFunds`. Record `credit()`/`debit()` (or `align()` for kind `align`) with metadata `reference` and `posting_uuid`.
4. Persist each aggregate with `persistForPosting()`. Apply the projection inside the same transaction: `CreditAccount`/`DebitAccount` for each stored balance event (they claim it), then one `TransactionProjection` per leg (`reference` = posting reference, `transaction_group_uuid` = posting uuid, `type` = `historyType`, `amount` = `abs(delta)`, `status` = `completed`, `hash` = sha3-512 of the posting uuid and the leg index). An `align` leg changes neither the row nor the history.
5. After the commit, run the stored events' handlers (`handleForAggregateRoot()`), so reactors run and the queued projector sees its claim.
6. After an `InsufficientFunds` rollback, persist `AccountLimitHit` on the source aggregate (best effort, logged on failure) and rethrow.

- [ ] **Step 1: Write the failing tests** in `LedgerPostingServiceTest.php`:
  - `it books a transfer once: aggregates, balances and two history rows move, one posting`
  - `it returns the existing posting for a repeated reference without moving money` (Review Focus 1, sequential form)
  - `it throws PostingConflict when a reference is reused with different legs` (Review Focus 2)
  - `it refuses a transfer to the same account and asset` (Review Focus 3)
  - `it throws InsufficientFunds from the aggregate balance, even when the row shows more, and changes nothing`
  - `it refuses a frozen account`
  - `it records an align leg on the aggregate without changing the row or writing history`
  - `it retries when another posting moved the aggregate version first` (Review Focus 6, sequential form: a stale aggregate persisted between retrieve and persist)
  - `a queued AccountProjector delivery of a posted event changes nothing`
- [ ] **Step 2: Run them.** Run: `pest tests/Feature/Ledger/LedgerPostingServiceTest.php --default-time-limit=300`. Expected: FAIL, class not found.
- [ ] **Step 3: Implement** the classes, the aggregate changes, the migrations and the model above.
- [ ] **Step 4: Run them again.** Same command. Expected: PASS. Also run `tests/Feature/Account` and `tests/Unit/Domain/Account` (aggregate tests). Expected: PASS.
- [ ] **Step 5: Multi-connection test.**
  - Add `LedgerPostingServiceMultiConnectionTest.php` (real MySQL, `force_real_tenant_connection`, assets seeded for the FK).
  - Cover a transfer posting on real separate sessions, and the version race of Review Focus 6. Follow the pattern in `tests/MultiConnection/` and call the service directly, not via HTTP.
  - Expected: PASS.
- [ ] **Step 6: Commit** `feat(ledger): one posting service on the account event stream`.

### Task 2: Asset transfers post first, then record (batches, conversions, GCU, GraphQL initiate)

**Files:**
- Modify:
  - `app/Domain/Batch/Activities/ProcessBatchItemActivity.php`
  - `app/Domain/Wallet/Activities/ConvertAssetActivity.php`
  - `app/Domain/Asset/Services/AssetTransferService.php`
  - `app/Domain/Asset/Workflows/Activities/{Initiate,OptimizedInitiate,Complete,Fail}AssetTransferActivity.php`
  - the GCU buy/sell path used by `app/Http/Controllers/Api/V2/GCUTradingController.php`
  - `app/Domain/Asset/Projectors/AssetTransferProjector.php`
- Test: `tests/Feature/Ledger/AssetTransferPostingTest.php`. Also update the existing batch, conversion and GCU tests that assert on balances.

**Interfaces:**
- Consumes: `LedgerPostingService::post`, `find` (Task 1).
- Produces: the reference format `asset_transfer:{transferId}`, where `transferId` is the existing deterministic aggregate id (`ProcessBatchItemActivity::transferId()`, `ConvertAssetActivity`'s derived id). A conversion uses kind `conversion` with two legs on one account, one per asset. A transfer uses kind `transfer`.

**Behaviour:**
1. Each caller builds the legs from the amounts it books today.
2. It posts first.
3. Only when the aggregate's status is not `completed` does it `initiate(...)->complete(...)->persist()`.
4. On retry, when the posting exists but the aggregate is not completed, it completes the aggregate and does not post again.
5. `InsufficientFunds` maps to each caller's existing refusal (`BatchItemRefused('Insufficient balance')`, the conversion's existing message). Callers drop their unlocked pre-read of the balance.
6. `AssetTransferProjector::onAssetTransferCompleted` keeps only its log line: no balance change, no history and no claim.

- [ ] **Step 1: Write the failing tests:**
  - `batch item moves money once and its transfer record is completed`
  - `a retry after the posting committed but before the record persisted completes the record and moves nothing` (Review Focus 4). Simulate this by posting with the item's reference first, then running the activity.
  - `a stored completed event can only exist when the posting exists` (assert for batch, conversion and GCU)
  - `conversion books both assets on one account in one posting`
  - `replaying AssetTransferProjector changes no balance and writes no history` (Review Focus 5)
- [ ] **Step 2: Run them.** Expected: FAIL, because the balances move twice or the record exists without a posting.
- [ ] **Step 3: Implement** the behaviour above.
- [ ] **Step 4: Run them, plus the existing tests in `tests/Feature/Batch`, `tests/Feature/Wallet`, `tests/Feature/Asset` and `tests/Feature/Basket`.** Expected: PASS.
- [ ] **Step 5: Commit** `fix(ledger): asset transfers move money before they are recorded`.

### Task 3: Wallet path (deposit, withdraw, transfer, `WalletService`, custodian sync)

**Files:**
- Modify:
  - `app/Domain/Wallet/Activities/{Deposit,Withdraw}AssetActivity.php`
  - `app/Domain/Wallet/Workflows/WalletTransferWorkflow.php`
  - `app/Domain/Wallet/Services/WalletService.php`
  - `app/Domain/Account/Actions/{Credit,Debit}Account.php`
  - `app/Http/Controllers/Api/TransferController.php`: only its unlocked pre-check, which goes away; the response shape is unchanged.
- Create: `app/Domain/Wallet/Activities/TransferAssetActivity.php`
- Test: `tests/Feature/Ledger/WalletPostingTest.php`. Also update the existing transfer and wallet tests.

**Interfaces:**
- Consumes: Task 1.
- Produces:
  - `TransferAssetActivity::execute(AccountUuid $from, AccountUuid $to, string $assetCode, int $amount, ?string $reference): bool`, with reference `wallet_transfer:{workflowId}:{index}`;
  - deposit and withdraw references `wallet_deposit:{workflowId}:{index}` and `wallet_withdraw:{workflowId}:{index}` (`$this->workflowId()` and `$this->index` on `Workflow\Activity`).

**Behaviour:**
1. `WalletTransferWorkflow::execute` keeps its signature. It runs one `TransferAssetActivity`, which posts both legs at once, in place of the withdraw and deposit child workflows and their compensation.
2. The Wallet deposit and withdraw activities post a single leg.
3. `NotEnoughFunds` is still the exception callers see on a short debit. Map `InsufficientFunds` to it, so `TransferController`'s error response is unchanged.
4. These paths keep recording `AssetBalanceAdded`/`AssetBalanceSubtracted`, but through the service, so the projection happens in the same transaction and the queued projector finds its claim.
5. `CreditAccount`/`DebitAccount` stay the only projection code for these events.

- [ ] **Step 1: Write the failing tests:**
  - `POST /api/transfers moves money once and answers as before` (assert the JSON shape against the current test fixture)
  - `a short transfer answers with the existing insufficient-funds error and moves nothing`
  - `a retried TransferAssetActivity moves money once`
  - `replaying AccountProjector changes no balance` (Review Focus 5)
  - `custodian:sync-balances still moves the account through the service`
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement** the behaviour above.
- [ ] **Step 4: Run** `tests/Feature/Wallet`, `tests/Feature/Account`, `tests/Feature/Api` and `tests/MultiConnection`. Expected: PASS.
- [ ] **Step 5: Commit** `fix(ledger): wallet deposits, withdrawals and transfers use the posting service`.

### Task 4: Remaining writers (asset deposit and withdraw, `AccountCreditService`, bank withdrawal debit)

**Files:**
- Modify:
  - `app/Domain/Asset/Workflows/Activities/{Deposit,Withdraw}AssetActivity.php`
  - `app/Domain/Asset/Projectors/AssetTransactionProjector.php` (it becomes balance-neutral)
  - `app/Domain/Account/Services/AccountCreditService.php`
  - the Payment `DebitAccountActivity`
- Test: `tests/Feature/Ledger/DepositWithdrawPostingTest.php`. Also update `tests/MultiConnection/HyperSwitch/*`.

**Interfaces:**
- References:
  - `asset_deposit:{workflowId}:{index}` and `asset_withdraw:{workflowId}:{index}`;
  - `credit:{source}:{intentId}`, where `source` is `hyperswitch` or `stripe` (each already has its intent id);
  - `bank_withdrawal:{withdrawalId}`.

**Behaviour:**
- A short asset withdrawal throws `InsufficientFunds`, which is non-retryable. It no longer logs and returns success.
- `AccountCreditService` keeps its public method and return value, and now writes a history row.

- [ ] **Step 1: Write the failing tests:**
  - `a short asset withdrawal is refused and moves nothing` (today it reports success)
  - `a HyperSwitch credit delivered twice credits once and writes one history row`
  - `two concurrent bank-withdrawal debits cannot both pass` (multi-connection)
  - `replaying AssetTransactionProjector changes no balance`
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the HyperSwitch, Payment, Asset and MultiConnection suites. Expected: PASS.
- [ ] **Step 5: Commit** `fix(ledger): deposits, credits and bank withdrawals use the posting service`.

### Task 5: USD deposits and withdrawals reach the balance

**Files:**
- Modify:
  - the `app/Domain/Account/Workflows/{DepositAccountWorkflow,WithdrawAccountWorkflow}` activities, so that they post a USD leg through the service in place of the `MoneyAdded`/`MoneySubtracted` event they record today (the aggregate already counts old Money events as USD, Task 1; recording both would count the money twice);
  - keep `AccountService`'s public methods unchanged. If a caller needs the legacy `TransactionAggregate` state, ledger a ruling.
- Test: `tests/Feature/Ledger/UsdPostingTest.php`.

- [ ] **Step 1: Write the failing tests** `a USD deposit through POST /api/accounts/{uuid}/deposit raises account_balances.USD and the aggregate's USD balance once` and `a USD withdrawal larger than the aggregate's USD balance is refused`. It needs `direct_funding_enabled` on in the test.
- [ ] **Step 2: Run it.** Expected: FAIL, the balance is unchanged.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `tests/Feature/AI/MCP/LedgerToolsAmountTest.php` and `tests/Feature/Account`. Expected: PASS.
- [ ] **Step 5: Commit** `fix(ledger): USD deposits and withdrawals change the balance`.

### Task 6: Aligning old balances, verification and replay safety

**Files:**
- Create: `app/Console/Commands/LedgerAlignBalancesCommand.php` (`ledger:align-balances`) and `app/Console/Commands/LedgerVerifyBalancesCommand.php` (`ledger:verify-balances`)
- Modify: `routes/console.php`, to schedule the verify command daily at 02:15 with `withoutOverlapping()`
- Test: `tests/Feature/Ledger/LedgerVerifyBalancesTest.php`

**Behaviour:**
- **`ledger:align-balances`:**
  - for every `account_balances` row, and for every asset an account's aggregate holds without a row, compares the aggregate balance with the row;
  - prints each difference; with `--apply` posts one `align` posting per difference (reference `align:{account_uuid}:{asset_code}:{aggregate version}`), so the aggregate matches the row and the row does not move;
  - a second run finds nothing to align.
- **`ledger:verify-balances`:**
  - compares each row's balance with its account aggregate's balance;
  - lists the asset transfer and asset transaction stored events that have no `applied_stored_events` claim (old events that never moved money);
  - exits 1 on any mismatch and logs CRITICAL;
  - with `--json`, prints the findings;
  - writes nothing.

- [ ] **Step 1: Write the failing tests:**
  - `verify passes after align plus postings`
  - `verify fails and names the row when a balance is changed outside the service`
  - `verify lists an old completed transfer event that never moved money`
  - `align is a dry run without --apply, and a second --apply run records nothing`
  - `event:replay of all balance projectors leaves balances and history unchanged` (Review Focus 5, end to end)
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them.** Expected: PASS. Then run the full suite: `pest --parallel --default-time-limit=300`. Expected: PASS, except for failures already known on main, which go in the ledger by name.
- [ ] **Step 5: Docs.**
  - Add a `ledger:verify-balances` and `ledger:align-balances` section to `docs/OPERATIONAL_RUNBOOK.md`.
  - Add a CLAUDE.md pitfall row: "Change a custodial balance only through `LedgerPostingService`; the account aggregate is the truth and `account_balances` its projection. A direct `account_balances` write fails `ledger:verify-balances`."
- [ ] **Step 6: Commit** `feat(ledger): align old balances, verify them daily, replay-safe projectors`.

### Deploy notes (after merge, owner approval needed)

1. Take the usual backup off the box.
2. Deploy, which runs `migrate --force` and creates the `ledger_postings` table.
3. Run `ledger:align-balances` (dry run), show the differences to the owner, then with their approval `ledger:align-balances --apply` and `ledger:verify-balances`. Expected: no mismatch.
4. Ledger the output and compare it with Task 0.
5. Everything else stays switched off. The only live behaviour change on zelta.app is in the transfer endpoints: they still decide on the aggregate, but after the align step the aggregate holds the money the row shows, so transfers that fail today for lack of funds can start to succeed.

Out of scope, listed for the owner:
- `BasketAccountService` direct writes (Basket module off on zelta.app);
- the legacy `accounts.balance` writers in Lending and the demo services;
- the custodian sync's choice of truth.
