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
- No change to the card (Lepo) pipelines, which belong to the Zelta work. Cards are pilot-only and SEPA is off on Zelta.

## Approaches

1. **Reuse the existing account freeze and user block (chosen).** The ledger already refuses every posting from a frozen account except deposits. `user:block` already ends every sign-in, token, API key, MCP grant and web session, and `RefuseBlockedAccounts` refuses every authenticated call. Together they stop the wallet send (which we prepare and sponsor), conversions, card actions, exchange and transfers. Little new code is needed, and the freeze can be checked with the existing operator tools.
2. **A new sanctions flag checked in every money path.** It is precise, but it needs changes in many domains, including the Zelta wallet and card code. A missed path would leak.
3. **Freeze the accounts only.** Accounts on our ledger would stop, but the non-custodial wallet send and the card actions would go on. The review asks for every channel, so this approach falls short.

## Design

### Freeze on confirmation

`CustomerScreening::decide(..., 'confirmed')` calls `SanctionsFreeze::apply($customer, $operator, $case)`:

- Every account of the customer is frozen by staff (`Account::recordFreeze(byStaff: true)`). Incoming money still lands on a frozen account and stays there, as a freeze requires.
- The user is blocked through `AccountBlocker` (the code of `user:block`, moved into a service that the command now uses). The reason starts with `sanctions:` and names the case.
- A case `customer_frozen` lists what sits outside our ledger for the operator: the number of cards, wallet addresses and the Bridge customer. The operator freezes those with the provider and follows the reporting steps.
- An event `frozen` is stored (below). Confirming again changes nothing more.

Ruling: clearing a confirmed hit later does not lift the freeze or the block. A confirmed hit means an operator decided this is the listed person. Undoing that takes a deliberate step: the case tells the operator to unfreeze the accounts and run `user:unblock`. If this ruling is wrong, an operator has to lift a mistaken freeze by hand.

### Release of frozen incoming money

The release of a frozen incoming payment checks the payee customer first. This covers "credited" on SEPA and the release on the Finventi rails (received SWIFT and T2 credits, and direct debit collections). A customer who is not clear now is refused with a message, as `decideHeld` already does for outgoing payments.

### Evidence

- `sepa_customer_screening_events` (append-only, no foreign key): `user_id`, `user_uuid`, `event` (`hit`, `clear`, `unavailable`, `confirmed`, `cleared`, `frozen`), `entity_key`, `matched_name`, `list_name`, `subject_source`, list version (`list_id`, `global_file_id`), `operator_id`, `note`, `created_at`. A row is written when a customer's stored outcome or matched entry changes, and on every decision and freeze.
- `sepa_screening_runs` (no foreign key): `trigger` (`daily`, `list_import`), the list version, `started_at`, `finished_at`, and the counts of customers clear, hit and unavailable.
- `sepa_screening_clearances.user_id` and `sepa_exceptions.user_id` (nullable, indexed, no foreign key) link clearances and cases to the customer. The migration fills the case column from `details.user_id`.
- The current-state row in `sepa_customer_screenings` keeps its cascade delete. The events, runs, clearances and cases have no foreign key to the user and stay. Personal data erasure anonymises the user row and keeps these rows under the eight-year duty.

## Testing

- Confirming a hit freezes every account of the customer and blocks the user. A posting from a frozen account is refused, and a deposit lands. The case lists the outside positions. Confirming twice changes nothing more.
- Clearing a confirmed hit leaves the freeze and the block, and the case says how to lift them.
- "credited" on a frozen incoming SEPA payment is refused while the customer is not clear, and works once they are. The same holds on the Finventi rails.
- Events are written for a new hit, a clear result, a changed entry and each decision, and not for a repeated identical result. A run row is written by the daily run and after a list import. Events and runs survive the user's deletion. Customer clearances and cases carry the user id.
