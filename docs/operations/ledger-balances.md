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

Before this change, some balances were written straight into `account_balances` (card and bank deposits, for example). Their streams do not know them. Align them once, after the migration that creates `ledger_postings`:

1. Take the usual backup off the server first.
2. Run the dry run and show its output to the owner:

   ```bash
   php artisan ledger:align-balances
   ```

   It lists every account and asset whose stream differs from its row, with the delta.
3. With the owner's approval, record the alignments:

   ```bash
   php artisan ledger:align-balances --apply
   ```

   Each difference gets one `align` posting, an `AssetBalanceAligned` event on the stream. No balance row moves and no history row is written.
4. Check the result:

   ```bash
   php artisan ledger:verify-balances
   ```

   Expected: "All account balances match their streams."

Running `--apply` a second time finds nothing to align.

After the alignment, transfers check the money the row shows. A transfer that failed before for lack of funds, because its stream was empty, can now succeed. Tell the owner this before you apply.

## Daily: ledger:verify-balances

The scheduler runs `ledger:verify-balances` every day at 02:15. Its output goes to `storage/logs/ledger-verify-balances.log`. The command writes nothing. It does two things:
- **Mismatches.** It compares every `account_balances` row with its stream. When any differ, it logs CRITICAL and exits 1.
- **Old records.** It lists old completed asset transfers and asset transactions that never moved money, as warnings. These records have no posting and were never applied by the old projectors. They come from before this change, so they are not new errors. Do not apply them by hand.

`--json` prints both lists as JSON.

### When it reports a mismatch

1. Find out who wrote the row. Search the code for direct `account_balances` writes, and the history for changes without a `ledger_postings` reference.
2. Never edit the row to match. Decide with the owner which number is true. Then record the difference through the service: an `align` posting when the row is right, or a real correcting posting when the stream is right.
3. Run `ledger:verify-balances` again.

## Replays

`event:replay` is safe for balances. `AssetTransferProjector` and `AssetTransactionProjector` only log. `AccountProjector` claims each stored event in `applied_stored_events`, and a posting claims its events when it projects them. A replay therefore moves no money and writes no history.
