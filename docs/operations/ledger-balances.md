# Account Balances Operator Runbook

This runbook is for operators. It explains where a custodial balance comes from, how to check it, and what to do once at deploy and when the daily check fails.

## How a balance works

Each account has an event stream. The stream is the `Account\Aggregates\AssetTransactionAggregate` stored in the tenant `transactions` table. The stream is the truth for every balance. The `account_balances` table is its projection: it shows the same numbers so they can be read quickly.

Every balance change goes through `LedgerPostingService`. One posting records the following in one database transaction:
- the stream events;
- the change to the `account_balances` row;
- one history row in `transaction_projections` for each account it touches;
- a row in `ledger_postings` with a unique reference.

The reference is the caller's idempotency key, for example `asset_transfer:{transferId}`, `wallet_transfer:{workflowId}:{index}` or `credit:hyperswitch:{paymentId}`. A retried job finds its posting and moves no money twice.

Never change `account_balances` directly. A row changed any other way no longer matches its stream, and the daily check reports it.

## Once at deploy: align the old balances

Before this change, some balances were written straight into `account_balances` (card and bank deposits, for example). Their streams do not know them. Until they are aligned, every debit from such an account is refused. Align them once, as part of the deploy that introduces `ledger_postings`, while nothing else moves money.

**Before the deploy (read-only):**
1. **Baseline.** Record the counts and keep the output with the deploy notes:
   - `SELECT COUNT(*), SUM(balance <> 0) FROM account_balances;`
   - `SELECT event_class, COUNT(*) FROM transactions GROUP BY 1;`
   - `SELECT event_class, COUNT(*) FROM stored_events WHERE event_class LIKE 'asset_transfer%' OR event_class = 'asset_transaction_created' GROUP BY 1;`
2. **Workflows in flight.** The release before this change does not have the command yet, so run the query on the server:

   ```sql
   SELECT id, class, status, created_at, updated_at FROM workflows
   WHERE status IN ('pending','running','waiting')
     AND (class LIKE 'App\\\\Domain\\\\Wallet\\\\Workflows\\\\%'
       OR class LIKE 'App\\\\Domain\\\\Asset\\\\Workflows\\\\%'
       OR class LIKE 'App\\\\Domain\\\\Account\\\\Workflows\\\\%'
       OR class LIKE 'App\\\\Domain\\\\Payment\\\\Workflows\\\\%'
       OR class LIKE 'App\\\\Domain\\\\Batch\\\\Workflows\\\\%');
   ```

   From this release on, `php artisan ledger:in-flight-workflows` lists the same workflows and exits 1 when any are open.

   A workflow that started under the old code replays its history by position under the new code. It can pick up an unrelated result. For example, a wallet transfer that has been retrying its withdrawal would complete without crediting the recipient. A transfer a user asked for days ago would also run the moment its account is aligned. The owner decides each row: let it finish before the deploy, or mark it failed. Do not deploy while the command lists anything.

**The deploy:**
1. Take the usual backup off the server.
2. `php artisan down`. Stop the queue workers and the scheduler: `supervisorctl stop 'zelta-worker:*' zelta-scheduler`.
3. Deploy the code and run `migrate --force`, which creates `ledger_postings`.
4. Run the dry run and show its output to the owner:

   ```bash
   php artisan ledger:align-balances
   ```

   It lists every account and asset whose stream differs from its row, with the delta.
5. With the owner's approval, record the alignments:

   ```bash
   php artisan ledger:align-balances --apply
   ```

   Each difference gets one `align` posting, an `AssetBalanceAligned` event on the stream. The delta is worked out again inside the posting transaction, with the row locked. No balance row moves and no history row is written. Running `--apply` a second time finds nothing.
6. `php artisan ledger:verify-balances`. Expected: "All account balances match their streams."
7. Start the workers and the scheduler again, then `php artisan up`.

After the alignment, transfers can spend the money the row shows. A transfer that failed before for lack of funds, because its stream was empty, can now succeed. Tell the owner this before you apply.

## Daily: ledger:verify-balances

The scheduler runs `ledger:verify-balances` every day at 02:15. Its output goes to `storage/logs/ledger-verify-balances.log`. The command writes nothing. It does two things:
- **Mismatches.** It compares every `account_balances` row with its stream. When any differ, it logs CRITICAL and exits 1.
- **Old records.** It lists old completed asset transfers and asset transactions that never moved money, as warnings. These records have no posting and were never applied by the old projectors. They come from before this change, so they are not new errors. Do not apply them by hand.

`--json` prints both lists as JSON.

### When it reports a mismatch

1. Find out who wrote the row. Search the code for direct `account_balances` writes, and the history for changes without a `ledger_postings` reference.
2. Never edit the row to match. Decide with the owner which number is true. Then record the difference through the service: an `align` posting when the row is right, or a real correcting posting when the stream is right.
3. Run `ledger:verify-balances` again.

## Errors a caller can see

- `InsufficientFunds`: the stream does not hold the amount. Nothing is booked, and the error is not retried.
- `PostingRefused`: the account is missing, or a frozen account would pay out. A frozen account can still receive a deposit. This error also covers legs that do not fit their kind (a deposit must credit, a withdrawal must debit, a transfer needs one debit and one credit). Nothing is booked.
- `PostingConflict`: the reference was booked before with different money. This is a bug in the caller.
- `BalanceDrift`: the `account_balances` row holds less than the stream says, or it is missing. Nothing is booked and the error is logged CRITICAL. Find the cause with `ledger:verify-balances` before anything else.

If an event handler fails after a posting has committed, the failure is logged CRITICAL with the posting reference. The money has moved, so the posting is reported as booked. Look into the handler. Do not book the posting again.

## Production switches

Two switches in `config/ledger.php` keep money paths closed outside local, testing and demo.

- `LEDGER_DIRECT_FUNDING_ENABLED` controls the demo endpoints that credit or debit a balance without a payment rail. These include the API account deposit and withdraw, opening balances, the BIAN API, transaction reversal and the simulated web wallet deposits. It is off by default in every other environment. `ops:verify-env` fails a production deploy while it is on, unless `LEDGER_DIRECT_FUNDING_ACKNOWLEDGED=true` confirms a production-mode demo.
- `BATCH_PROCESSING_ENABLED` controls bulk transfers and payments. It is off by default in the same way. While it is off, `batch:start-scheduled` does nothing and a batch queued earlier moves no money.

Keep both switches off on Zelta.

## Replays

`event:replay` is safe for balances. `AssetTransferProjector` and `AssetTransactionProjector` only log. `AccountProjector` claims each stored event in `applied_stored_events`, and a posting claims its events when it projects them. A replay therefore moves no money and writes no history.
