# SEPA sanctions: freezing a confirmed customer, and keeping the evidence

Step 2 of the sanctions work, after the legal review of 2026-12-18 (points M1 and S5). The review itself stays outside the repository.

## Why

A confirmed customer hit stops only SEPA today. The customer can still send from the wallet, load a card, exchange and transfer inside the platform. EU sanctions rules ask for a freeze of all of a listed person's funds. They also forbid making funds or economic resources available to that person. An operator can also release frozen incoming money without checking the customer again.

The screening evidence is one row per customer that every check overwrites. That row is deleted with the user. The law asks for eight years of evidence.

## Goals

- A confirmed customer hit freezes the whole customer, on every channel we run.
- Frozen incoming money is released only to a customer who is clear at that moment.
- Every screening result, decision and freeze is kept as an event that survives the user's deletion. Every run of the customer screening is recorded with its list version.

## Non-goals

- The card provider's balance and on-chain balances are not ours to freeze. The operator acts there, from a case (below).
- Four-eyes approval of releases and decisions belongs to step 3.
- Reporting to the Financial Crime Investigation Service belongs to step 4.
- No change to the card (Lepo) pipelines beyond one guard: the top-up and withdrawal jobs skip a blocked account. The pipelines belong to the Zelta work.

## Approaches

1. **Reuse the existing account freeze and user block (chosen).** The ledger already refuses every posting from a frozen account except deposits. `user:block` already ends every sign-in, token, API key, MCP grant and web session, and `RefuseBlockedAccounts` refuses every authenticated call. Together they stop the wallet send (which we prepare and sponsor), conversions, card actions, exchange and transfers. Little new code is needed, and the freeze can be checked with the existing operator tools.
2. **A new sanctions flag checked in every money path.** It is precise, but it needs changes in many domains, including the Zelta wallet and card code. A missed path would leak.
3. **Freeze the accounts only.** Accounts on our ledger would stop, but the non-custodial wallet send and the card actions would go on. The review asks for every channel, so this approach falls short.

## Design

### Freeze on confirmation

`CustomerScreening::decide(..., 'confirmed')` calls `SanctionsFreeze::apply($customer, $operator, $case)`:

- The user is blocked first, through `AccountBlocker` (the code of `user:block`, moved into a service that the command now uses). The block ends every request at once. The reason starts with `sanctions:` and names the case.
- Every account of the customer is frozen by staff (`Account::recordFreeze(byStaff: true)`). Nothing is paid out of a frozen account; a deposit such as a refund is still booked. Money sent to the customer is frozen as a payment for an operator (SEPA, SWIFT, T2), never sent back: the sanctions checks come before the frozen-account return.
- A case `customer_frozen` lists what sits outside our ledger for the operator: the number of cards, wallet addresses and the Bridge customer. The operator freezes those with the provider and follows the reporting steps.
- An event `frozen` is stored (below). Applying it again changes nothing while the freeze holds.
- `sepa:scan-exceptions` (every five minutes) applies the freeze again to every customer whose hit is confirmed, without an operator. That completes a freeze that stopped halfway, freezes an account opened later, puts back a freeze lifted without clearing the hit, and freezes customers confirmed before this change. `user:unblock` refuses a customer whose hit is confirmed.
- The card top-up and card withdrawal jobs move no money for a blocked account; it waits where it is. This is the only change in the card code.
- A payment waiting for a second signature at Finventi is signed only while its payer is clear.

Ruling: clearing a confirmed hit later does not lift the freeze or the block. A confirmed hit means an operator decided this is the listed person. Undoing that takes a deliberate step: the case tells the operator to unfreeze the accounts and run `user:unblock`. If this ruling is wrong, an operator has to lift a mistaken freeze by hand.

### Release of frozen incoming money

The release of a frozen incoming payment checks the payee customer first. This covers "credited" on SEPA and the release on the Finventi rails (received SWIFT and T2 credits, and direct debit collections). A customer who is not clear now is refused with a message, as `decideHeld` already does for outgoing payments.

### Evidence

- `sepa_customer_screening_events` (append-only, no foreign key): `user_id`, `user_uuid`, `event` (`hit`, `clear`, `unavailable`, `confirmed`, `cleared`, `frozen`), `entity_key`, `matched_name`, `list_name`, `subject_source`, list version (`list_ref`), `operator_id`, `note`, `created_at`. A row is written when a customer's stored outcome or matched entry changes, and on every decision and freeze.
- `sepa_screening_runs` (no foreign key): `trigger` (`daily`, `list_import`), the list version, `started_at`, `finished_at`, and the counts of customers clear, hit and unavailable.
- `sepa_screening_clearances.user_id` and `sepa_exceptions.user_id` (nullable, indexed, no foreign key) link clearances and cases to the customer. The migration fills the case column from `details.user_id`.
- The current-state row in `sepa_customer_screenings` keeps its cascade delete. The events, runs, clearances and cases have no foreign key to the user and stay. Personal data erasure anonymises the user row and keeps these rows under the eight-year duty.

## Testing

- Confirming a hit freezes every account of the customer and blocks the user. A posting from a frozen account is refused, and a deposit lands. The case lists the outside positions. Confirming twice changes nothing more.
- Clearing a confirmed hit leaves the freeze and the block, and the case says how to lift them.
- "credited" on a frozen incoming SEPA payment is refused while the customer is not clear, and works once they are. The same holds on the Finventi rails.
- Events are written for a new hit, a clear result, a changed entry and each decision, and not for a repeated identical result. A run row is written by the daily run and after a list import. Events and runs survive the user's deletion. Customer clearances and cases carry the user id.

## After the final review

The review found that the account freeze made received SWIFT and T2 money go back to the payer, because the frozen-account return came before the sanctions checks. The order is now the one incoming SEPA uses. It also found that the card jobs kept moving money, that a freeze could be lifted without a check, and that a payment waiting for a second signature could still be signed. Those are closed as described above.

Left for later, by ruling:

- A direct debit collection for a frozen account is parked for an operator as unbooked before the sanctions check, so its case is not marked as frozen money. The money stays with us either way.
- A cleared customer whose freeze an operator has not lifted yet gets incoming SEPA sent back with AC06. That is a namesake's payment, and the operator lifts the freeze.
- Bridge virtual accounts and pushes, agent keys and agent wallets, and accounts the customer controls but does not own are not frozen by this step. The case lists the Bridge customer.
- The evidence has no deletion after eight years yet, and a rollback of the migration drops the evidence tables.

