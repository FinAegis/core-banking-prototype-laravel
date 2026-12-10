# SEPA and SEPA Instant connector through CENTROlink: design

Date: 2026-12-10. Owner: Marijus Planciunas. Status: draft for approval.

## Intent

A new Lithuanian core banking platform, Serdis, has announced that it gets payment-system connectors from Inventi. FinAegis is open source under the Apache 2.0 licence. The owner wants to show that FinAegis gives the same connection for free. A licensed company would then need its own access to the payment system and an installation of FinAegis.

This project builds the first connector to an honest, working level. It covers SEPA credit transfers and SEPA instant credit transfers through CENTROlink, the retail payment system of the Bank of Lithuania. CENTROlink is linked to the European systems STEP2, RT1 and TIPS, so one connection reaches all of SEPA. The public FinAegis pages are updated only after the connector works.

Success means three things. A visitor on the FinAegis demo site can send a SEPA payment and an instant payment, and watch them settle against a simulated payment system. A visitor can also receive a payment from that system. Every claim on the page is true when someone reads the code.

## What exists today

- `app/Domain/ISO20022` builds and reads pain.001, pain.008, pacs.002, pacs.003, pacs.004, pacs.008, camt.053 and camt.054. These are the versions the European Payments Council uses: pacs.008.001.08, pacs.002.001.10 and pacs.004.001.09. Messages for recall (camt.056), the answer to a recall (camt.029) and the status inquiry (pacs.028) are missing.
- `app/Domain/Banking/Services/SepaCreditTransferService` builds a pain.001 or pacs.008 and returns it. It sends nothing, and its status method always answers "pending".
- `app/Domain/PaymentRails` has the `SEPA` and `SEPA_INSTANT` rails in its enum. The router sends both to a stub dispatcher.
- Accounts (`app/Domain/Account/Models/Account`) have no IBAN.
- `LedgerPostingService` is the only writer of custodial balances. It books single-leg and multi-leg postings with an idempotent reference.
- `resources/views/features/payment-rails.blade.php` and `iso20022.blade.php` say honestly that the SEPA parts are a demo at the message layer.

## What a company needs besides FinAegis

The page must state these plainly, because the connector does not replace them:

1. An EEA licence as a bank, an electronic money institution or a payment institution.
2. A participant agreement with the Bank of Lithuania for CENTROlink. A direct participant holds an account in the system. A new indirect participation model starts on 1 January 2027.
3. Adherence to the European Payments Council's SEPA Credit Transfer and SEPA Instant Credit Transfer schemes, and to the Verification of Payee scheme.
4. The technical connection to CENTROlink and the Bank of Lithuania's tests.

## Goals

1. Send SEPA credit transfers and SEPA instant credit transfers from a FinAegis account to any SEPA IBAN.
2. Receive both kinds into FinAegis accounts, each of which gets its own IBAN.
3. Follow each payment through its states: accepted, rejected, settled, returned and recalled. Use pacs.002 for status, pacs.004 for returns, camt.056 and camt.029 for recalls, and pacs.028 for instant payments whose outcome is unknown.
4. Book every money movement on the customer's account through `LedgerPostingService`, exactly once, even after a retry. An outgoing payment is a withdrawal when it is accepted for sending. A rejected or returned outgoing payment is refunded with its own posting. An incoming payment is a deposit when it is accepted.
5. Reconcile every day against the system's statement (camt.053). Each statement entry must match one booked payment by its end-to-end id and amount, and the day's net movement must match. Differences go to the operator exception queue.
6. Keep the connection to CENTROlink behind a transport interface. Ship a simulator of CENTROlink that behaves like the real system: it answers within the instant time limit, rejects bad payments, delivers incoming payments, runs settlement cycles for ordinary transfers and produces statements.
7. Check the payee's name before an outgoing payment (Verification of Payee), through an interface with a simulated directory. Answer incoming name checks for our own IBANs.
8. Give operators an admin view of payments, an exception queue and a manual recall.
9. Offer a customer API to send a payment, list payments and read one payment. Send events when a payment changes state.
10. Update the public pages. Show a status for each part: built, tested against the simulator, or tested with the Bank of Lithuania.

## Non-goals

- T2, SWIFT, Latvian EKS and reports to Lithuanian authorities. These are later projects, and each gets its own design.
- Sending SEPA direct debits through CENTROlink. pain.008 stays message-only for now.
- Currency exchange and card payments.
- A real connection to CENTROlink, to the Verification of Payee directory or to TIPS. We have no participant, and the CENTROlink technical connection description is not public.
- Certification by the Bank of Lithuania.

## Anti-goals

The project fails, even if the code works, if any of these happen:

- A page or document claims that the connector is certified, tested with the Bank of Lithuania or ready for production use.
- The simulator can run on a production installation.
- Money moves without a ledger posting, or one payment is booked twice.
- The page names features that exist only as messages.
- An instant payment is shown as failed while it may still settle. It must stay unknown until the status inquiry or the statement decides.

## Constraints

- Follow the European Payments Council rulebooks and implementation guidelines in force in 2026 for both schemes. Check the current maximum amount for instant payments in the rulebook; the existing routing rule caps it at 100,000 euros, which may be out of date.
- An instant payment must be answered within the scheme's time limit of 10 seconds. The incoming path for instant payments must not wait in the ordinary job queue.
- Instant payments run all day, every day. Ordinary transfers settle in the system's cycles.
- Money uses minor units and bcmath, never floats.
- Do not wrap ledger postings in a transaction on the default connection (the multi-connection rule in CLAUDE.md).
- Everything is off by default. The demo site turns it on with the simulator. `ops:verify-env` fails a production setup that uses the simulator.
- IBANs follow the Lithuanian format: LT, two check digits, a five-digit bank code and an eleven-digit account number, with the mod-97 check. The bank code and the BIC come from configuration.
- Card numbers, keys and partner documents never enter the repository.

## Approaches

1. **SEPA first and complete (chosen).** Build the whole SEPA path, with sending, receiving, statuses, returns, recalls, name checks, the ledger and a simulator. Show it on the demo site and then update the page. Add T2, SWIFT and reports one at a time later. Every claim is true. Publishing waits for several weeks of work.
2. **Everything at once, at the message layer.** Write messages and a thin simulator for every system. The list would be long and quick to produce, but none of it would be a working connector, and FinAegis texts have been corrected for this kind of overstatement before. Rejected.
3. **Page now, work later.** Announce the connectors as in development and build approach 1 behind it. This is the fastest answer to Serdis, but it carries no proof. The owner may still combine it with approach 1.

The owner chose approach 1 on 2026-12-10.

## Decisions taken

- The new code lives in a new domain module, `app/Domain/Sepa` (this is the builder's call to confirm). It reuses `app/Domain/ISO20022` for messages and plugs into `PaymentRailRouter` for the `SEPA` and `SEPA_INSTANT` rails. Old `SepaCreditTransferService` callers are moved to it.
- The transport is an interface with two implementations: the simulator and an unimplemented CENTROlink transport. The second one throws a clear "not configured" error and documents what a participant must fill in.
- There is no settlement account in the ledger (builder's question 1, my call). The ledger holds customer money only and refuses negative balances, so a mirror of the CENTROlink position would need an opening balance or double postings. The CENTROlink position is a separate record, reconciled against the statement, and never a custodial balance.
- Sanctions screening and anti-money-laundering checks go through a screening interface on both paths (builder's question 3, my call). The demo uses a simulated list. The interface must answer within the instant time limit. The page lists screening as the company's own duty.
- A recall of money already credited to our customer goes to the operator exception queue (builder's question 4, my call). The operator records the payee's consent or refusal and answers with camt.029. No automatic returns and no customer screen in this project.
- An IBAN is given to an account when SEPA is switched on for it. It is stored on its own table with a unique index.

## Left to the builder

- Table and class names, the state machine's exact states, and how events are named.
- How the simulator is driven on the demo site: a second simulated bank whose customers can pay FinAegis users, and an operator button to send a test payment.
- The page layout. It follows the existing feature pages and the writing rules in CLAUDE.md.
- The order of the milestones. A sensible order is IBANs and messages, then outgoing and incoming ordinary transfers, then instant payments, returns and recalls, then name checks, the admin view and the page.
