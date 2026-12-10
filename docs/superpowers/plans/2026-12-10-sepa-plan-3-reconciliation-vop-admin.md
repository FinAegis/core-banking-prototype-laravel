# SEPA connector, plan 3: reconciliation, name checks, screening and the admin view

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every day the connector compares its payments with the system's statement (camt.053), and every difference goes to the operator queue. Before an outgoing payment is sent, the payee's name is checked (Verification of Payee), and we answer name checks for our own IBANs. Both directions go through a sanctions and anti-money-laundering screening interface. Operators get an admin view to look at payments, work the queue, recall a payment and decide a stuck one. The old payment rails router sends SEPA through the connector.

**Architecture:** This plan builds on plans 1 and 2 (PR #1415 and #1416): `app/Domain/Sepa`, `SepaPayment` with `moveTo()` and its event stream, `SepaPaymentService`, `SepaInboundHandler`, `SepaRecallService`, `SepaExceptionQueue` and `SimulatorTransport`. The statement arrives like any other message from the system, through `InboundMessageSink`, and `SepaReconciliationService` checks it. Name checks and screening are two new interfaces with simulated implementations, kept apart from the CENTROlink transport, because in the real world they are separate services. The admin view is two Filament resources on top of a new `SepaOperatorActions` service, which the artisan commands use too.

**Tech Stack:** PHP 8.4, Laravel 12, Filament 3, Livewire, Pest, the ISO20022 module, `LedgerPostingService`, bcmath.

**Spec:** `docs/superpowers/specs/2026-12-10-sepa-centrolink-connector-design.md` (goals 5, 7 and 8, and the decisions on screening and on `PaymentRailRouter`).

**Later plans:**
- **Plan 4:** the demo pages and the public pages.

## Decisions for the owner to check

1. **A screening hit on an incoming payment rejects it** (reason `RR04`) and opens a case for the compliance officer. Some laws require the money to be frozen instead of sent back. Freezing needs a held balance that the ledger does not have, so a company that must freeze replaces this step. The CHANGELOG and the page say so.
2. **A name that does not match needs the customer's confirmation.** The API refuses the payment once with ERR_SEPA_009 and the check result. The customer then sends it again with `payee_check_accepted: true`. This follows the Verification of Payee rule that the payer decides after seeing the result.
3. **The statement decides an unknown instant payment only when it shows the payment.** If the statement does not show a payment we booked, a case opens, and the operator decides. A missing statement line never rejects a payment by itself.
4. **The old `SepaCreditTransferService` is deleted.** Nothing calls it except its own test, and it only builds messages that are never sent.

## Global Constraints

- Everything stays off by default (`SEPA_ENABLED=false`). In production, `ops:verify-env` fails a SEPA setup that uses the simulated transport, the simulated name check or the simulated screening.
- Money moves only through `LedgerPostingService`, one stable reference per operation, never inside `DB::transaction()` on the default connection. The references stay those of plans 1 and 2: `sepa:out:{uuid}`, `sepa:out:{uuid}:refund`, `sepa:in:{msg}:{e2e}` and `sepa:in:{msg}:{e2e}:return`. Reconciliation books no money.
- The CENTROlink position is never a custodial balance (spec decision). It lives only in the reconciliation record: opening and closing balance per statement.
- Screening must answer within `sepa.screening.budget_ms` (default 2000). An error or a slower answer counts as "not available", which refuses an outgoing payment and rejects an incoming one. Screening never lets money through without an answer.
- The name check never blocks a payment by itself. Only the customer's choice does.
- Message versions: camt.053.001.08 (existing). External XML is parsed with `LIBXML_NONET`, and built XML escapes all text.
- Operator actions require an admin (`SepaExceptionQueue::assertAdmin`), need a note when they change a payment, and write an audit row.
- Commits: `feat(sepa): …`, ending with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Tests pass `['read', 'write', 'delete']` to `Sanctum::actingAs()`. User-facing text is plain, in full sentences (CLAUDE.md).

## Review Focus

1. **The same statement arrives twice.** The second delivery changes nothing and opens no case. Task 2 tests it.
2. **The statement shows an unknown instant payment as settled, and then a late pacs.002 RJCT arrives.** The payment stays settled and gets no refund. Task 2 tests it.
3. **The statement shows money moving for a payment we rejected, or the operator rejected a payment that the system settled.** A `statement_conflict` case opens. It must never pass silently, and no second refund is booked. Task 2 tests both directions.
4. **The screening service throws or is slow on the instant path.** An outgoing payment is refused before any row or debit. An incoming one is rejected and never credited. Task 3 tests both.
5. **Someone uses the name check to learn the names behind our IBANs.** A close match returns only the holder's name, an unknown IBAN returns `not_possible` without an error, and the endpoint is limited to 30 checks a minute per user. Task 4 tests all three.

---

### Task 1: camt.053 that carries what reconciliation needs

**Files:**
- Modify: `app/Domain/ISO20022/ValueObjects/Camt053.php`, `app/Domain/ISO20022/Services/MessageParser.php` (new `parseCamt053`), and `MessageRegistry` if the parser map needs it.
- Test: `tests/Unit/Domain/ISO20022/ValueObjects/Camt053Test.php`

**Interfaces:**
- Produces:
  - **Optional entry keys:** `end_to_end_id` (written to `NtryDtls/TxDtls/Refs/EndToEndId`) and `bank_transaction_code` (`ESCT` for a credit transfer, `RRTN` for a return, written to `BkTxCd/Prtry/Cd`). Old callers that leave them out get the same XML as before.
  - **Signed balances:** `openingBalance` and `closingBalance` are signed decimal strings. The XML writes the absolute amount with `CRDT` for zero or more and `DBIT` for less than zero. The parser returns them signed.
  - **Escaping:** every text field is escaped.
  - `MessageParser::parseXml()` returns a `Camt053`.

- [ ] **Step 1: Write the failing tests.**
  - A statement with two entries round-trips through `parseXml()`: a DBIT ESCT entry with an end-to-end id, and a CRDT RRTN entry with `&` in the description.
  - A closing balance of `-125.50` is written as `125.50` with `DBIT`, and parses back as `-125.50`.
  - An entry without the new keys produces the same `<Ntry>` XML as today.
- [ ] **Step 2: Run them.** Expected: FAIL, because the parser is missing.
- [ ] **Step 3: Implement the value object changes and `parseCamt053`.**
- [ ] **Step 4: Run them.** Expected: PASS. Also run `tests/Unit/Domain/ISO20022`.
- [ ] **Step 5: Commit.** `feat(iso20022): camt.053 with end-to-end ids, signed balances and a parser`

### Task 2: Daily reconciliation and the simulator's statement

**Files:**
- Create:
  - migration `sepa_reconciliations`: id, `statement_message_id` unique, `business_date` (date), `opening_cents`, `closing_cents`, `entries_net_cents`, `booked_net_cents` (all bigint, signed), `entry_count`, `matched_count`, `status` (`matched` or `differences`), timestamps.
  - migration `sepa_statement_entries`: id, `sepa_reconciliation_id` FK cascade, `end_to_end_id`, `kind` (`payment_out`, `payment_in`, `return_in`, `return_out`), `amount_cents`, `sepa_payment_id` FK nullable nullOnDelete, `outcome` (`matched`, `unmatched`, `amount_mismatch`, `conflict`), index (`end_to_end_id`, `kind`).
  - `app/Domain/Sepa/Models/SepaReconciliation.php`, `SepaStatementEntry.php`.
  - `app/Domain/Sepa/Services/SepaReconciliationService.php`.
  - `app/Domain/Sepa/Console/Commands/SimulatorStatement.php` (`sepa:simulator-statement {--date=}`).
- Modify: `SepaInboundHandler` (route `Camt053` to the service), `SimulatorTransport` (new `produceStatement(DateTimeImmutable $day): Camt053`), `routes/console.php` (`sepa:simulator-statement` daily at 00:15 UTC for the previous day, only while `sepa.enabled` and the transport is the simulator).
- Test: `tests/Feature/Sepa/ReconciliationTest.php`

**Interfaces:**
- Consumes: `SepaPaymentService::applyStatus()`, `SepaExceptionQueue::open()`, the `sepa_events` stream.
- Produces:
  - `SepaReconciliationService::reconcile(Camt053 $statement): ?SepaReconciliation`. It returns null for a statement message id it has already seen.
  - **Entry kinds:**
    - DBIT ESCT is a `payment_out`, matched to an outgoing payment.
    - CRDT ESCT is a `payment_in`, matched to an incoming payment.
    - CRDT RRTN is a `return_in`: the return of our outgoing payment.
    - DBIT RRTN is a `return_out`: our return of an incoming payment.
    - Matching uses the end-to-end id and the direction. The amount must be equal, or the entry is an `amount_mismatch`.
  - **Matched, with an effect:** a `payment_out` for an outgoing instant payment in `unknown` settles it through `applyStatus(…, 'ACSC', null)`. This is how the statement decides an unknown payment.
  - **Conflict:** an entry for a payment whose state says no money moved is a `conflict`. That is a rejected outgoing or incoming payment, or a `return_in` for a payment that is not `returned`. No money is booked.
  - **Booked net:** the day's own movements come from `sepa_events` whose `to` is `settled`, `credited` or `returned`, recorded on the business date (UTC). `settled` counts as minus the amount, `credited` as plus, and `returned` as plus for outgoing and minus for incoming.
  - **Missing:** a movement of the business date with no matching entry in this statement.
  - **Cases** (`SepaExceptionQueue::open`), one per finding:
    - `statement_unmatched`: an entry with no payment. It has no payment link, and the details hold the entry.
    - `statement_amount_mismatch`, `statement_conflict` and `statement_missing`: linked to the payment.
    - `statement_balance_mismatch`: opens when `closing − opening ≠ entries net`, when the opening differs from the previous reconciliation's closing, or when `entries net ≠ booked net`. Its details hold the numbers.
  - The reconciliation status is `matched` only with no finding at all.
  - **Simulator statement:** `SimulatorTransport::produceStatement($day)` builds the statement only from `sepa_simulator_messages`, never from `sepa_payments`. It also delivers it through the sink.
    - It contains one entry for each of these events of that day:
      - an outgoing pacs.008 that `decide()` accepts, dated by its `processed_at` (this includes `TIMEOUT` payments, which the simulator settles but does not answer);
      - an incoming pacs.008 that we answered with an ACSC pacs.002, dated by our answer;
      - a pacs.004 sent by the simulator (`return_in`);
      - a pacs.004 we sent (`return_out`).
    - **Account and balances:** the account is `Iban::lithuanian(sepa.bank_code, '00000000000')`. The opening balance is the closing balance of the simulator's previous statement, or 0.

- [ ] **Step 1: Write the failing tests** in `ReconciliationTest.php`. Each test drives real payments through the simulator, then calls `produceStatement(today)` and checks the result:
  - **It matches a normal day.** An outgoing SCT is settled, an incoming SCT credited, and a `RETURN AC04` returned. The result is `status` `matched`, every entry `matched`, booked net equal to entries net, and no case.
  - **It settles an unknown instant payment that the statement shows.** A `TIMEOUT` payment is moved to `unknown`. After the statement it is `settled` and has no refund. A later pacs.002 RJCT delivered through the sink changes nothing: still `settled`, still no refund. (Review Focus 2)
  - **It opens one case for an entry with no payment.** The test feeds a hand-built `Camt053` with an unknown end-to-end id. One `statement_unmatched` case opens.
  - **It opens a conflict for money that moved on a payment we rejected, in both directions.** A rejected outgoing payment appears in a hand-built statement as DBIT ESCT, which gives `statement_conflict`. An SCT payment that is moved from `submitted` to `rejected` (`moveTo(Rejected)` plus `ensureRefund`, as the operator will do in Task 5) before the simulator's cycle settles it gives `statement_conflict` from the simulator's own statement, because the simulator still settles it. In both cases the balance shows one refund only. (Review Focus 3)
  - **It opens a missing case.** A settled payment whose simulator message row was deleted before the statement gives `statement_missing`.
  - **It opens a balance case.** A statement whose opening differs from the previous closing gives `statement_balance_mismatch`.
  - **It ignores the same statement delivered twice.** Delivering the XML a second time gives the same case count and the same payment states. (Review Focus 1)
  - **The schedule:** `sepa:simulator-statement --date=2026-12-09` gives exit 0, and the reconciliation row has business date `2026-12-09`.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement** the migrations, the models, the service, the handler routing, `produceStatement`, the command and the schedule entry.
- [ ] **Step 4: Run them.** Expected: PASS. Also run `tests/Feature/Sepa`.
- [ ] **Step 5: Commit.** `feat(sepa): daily reconciliation against the system statement`

### Task 3: Screening on both paths

**Files:**
- Create:
  - `app/Domain/Sepa/Contracts/SepaScreening.php`;
  - `app/Domain/Sepa/Screening/ScreeningSubject.php` (readonly: `direction`, `name`, `iban`, `amountCents`, `?remittanceInfo`);
  - `ScreeningResult.php` (readonly: `outcome` of `clear`, `hit` or `unavailable`, plus `?listName` and `?matchedName`);
  - `SimulatedSepaScreening.php`;
  - `ScreeningGate.php`.
- Modify:
  - `config/sepa.php`: a `screening` block with `provider` (`SEPA_SCREENING_PROVIDER`, default `simulated`), `budget_ms` 2000, and `simulated_names` with default `['SANCTIONED PERSON', 'BLOCKED COMPANY LTD']`.
  - `SepaServiceProvider` (binding), `SepaPaymentService::send()`, `SepaInboundHandler::receive()`.
  - `app/Domain/Sepa/Exceptions/SepaPaymentRefused.php`: add `public readonly array $context = []` as a second constructor parameter.
  - `config/error_codes.php`.
- Test: `tests/Feature/Sepa/ScreeningTest.php`

**Interfaces:**
- Produces:
  - `SepaScreening::screen(ScreeningSubject $subject): ScreeningResult`.
  - `ScreeningGate::check(ScreeningSubject $subject): ScreeningResult`. It wraps the bound screening. A `Throwable`, or an answer that takes longer than `budget_ms` (measured with `hrtime`), gives `unavailable` and a log line.
  - **The simulated list:** the subject's name is normalised (upper case, accents removed, punctuation and repeated spaces dropped). It is a hit when it equals a listed name or contains one as whole words.
  - **The outgoing path** (`send()`): screening runs after the idempotency replay and the frozen check, and before the name check, the row and the debit.
    - A `hit` refuses the payment with `ERR_SEPA_010` and opens a `screening_hit` case. The case has no payment link. Its details hold `direction`, `user_id`, `account_uuid`, `name`, `iban`, `amount` and `list`.
    - An `unavailable` answer refuses the payment with `ERR_SEPA_011` and opens no case.
  - **The incoming path** (`receive()`): screening runs after the row is recorded and before any credit or answer.
    - A `hit` moves the payment to `rejected` with reason `RR04`, answers RJCT RR04 and opens a `screening_hit` case linked to the payment.
    - An `unavailable` answer rejects with `MS03`, without a case.
  - **Error codes** (both 422):
    - ERR_SEPA_010: "This payment cannot be sent. Please contact support."
    - ERR_SEPA_011: "Payments cannot be checked right now. Please try again in a few minutes."

- [ ] **Step 1: Write the failing tests:**
  - **An outgoing hit:** a payment to `Sanctioned Person` is refused with ERR_SEPA_010 through the API. No row, no debit, and one `screening_hit` case.
  - **Screening that throws:** a screening binding that throws refuses an outgoing instant payment with ERR_SEPA_011, with no row and no debit. (Review Focus 4)
  - **Slow screening:** a binding that sleeps 50 ms with `budget_ms` 10 counts as unavailable. (Review Focus 4)
  - **An incoming hit:** an incoming SCT and an incoming instant payment from `Blocked Company Ltd.` are rejected with `RR04`. Neither is credited, the simulator receives an RJCT, and a case opens for each.
  - **Incoming, unavailable:** a throwing binding rejects an incoming instant payment with `MS03` and never credits it. (Review Focus 4)
  - **No false hit:** a name that only contains part of a listed name, such as `Person Sanctionedson`, is clear.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them.** Expected: PASS. Also run `tests/Feature/Sepa`. The earlier tests use names that are not on the list.
- [ ] **Step 5: Commit.** `feat(sepa): sanctions and anti-money-laundering screening on both paths`

### Task 4: Verification of Payee

**Files:**
- Create:
  - `app/Domain/Sepa/Contracts/PayeeVerifier.php`;
  - `app/Domain/Sepa/Payee/PayeeMatch.php` (enum: `Match` `match`, `CloseMatch` `close_match`, `NoMatch` `no_match`, `NotPossible` `not_possible`);
  - `PayeeCheck.php` (readonly: `result`, `?suggestedName`);
  - `PayeeNameMatcher.php`;
  - `PayeeDirectory.php`;
  - `SimulatedPayeeVerifier.php`;
  - `app/Http/Controllers/Api/Sepa/PayeeCheckController.php`.
- Modify:
  - `config/sepa.php`: a `vop` block with `provider` (`SEPA_VOP_PROVIDER`, default `simulated`).
  - `SepaServiceProvider`, `OutgoingPayment` (new `bool $payeeCheckAccepted = false`), `SepaPaymentService::send()`, `SepaPaymentController::store()` (field `payee_check_accepted`, boolean), `app/Domain/Sepa/Routes/api.php`, `config/error_codes.php`.
- Test: `tests/Unit/Domain/Sepa/PayeeNameMatcherTest.php`, `tests/Feature/Sepa/PayeeCheckTest.php`

**Interfaces:**
- Produces:
  - `PayeeNameMatcher::compare(string $holderName, string $givenName): PayeeMatch`. It returns `Match` or `CloseMatch` or `NoMatch`, and never `NotPossible`.
    - **Normalising:** lower case, accents removed, punctuation dropped, spaces collapsed. Legal-form words are dropped: `uab`, `ab`, `ltd`, `gmbh`, `sa`, `bv`.
    - **`Match`:** equal after normalising, or the same words in another order.
    - **`CloseMatch`:** one name is the other with initials (`J. Smith` against `John Smith`), or the similarity is 0.85 or more and below 1.0. Similarity is `1 − levenshtein / max(length)`.
    - **`NoMatch`:** anything else.
  - `PayeeDirectory::answer(Iban $iban, string $name): PayeeCheck`. It answers checks for our own IBANs. An IBAN we do not hold gives `NotPossible`.
    - It compares against the account owner's name (`User::name`).
    - A `CloseMatch` returns that name as `suggestedName`. Nothing else about the account is returned.
  - `PayeeVerifier::verify(Iban $iban, string $name): PayeeCheck`.
    - `SimulatedPayeeVerifier` asks `PayeeDirectory` for IBANs with our bank code.
    - For any other IBAN it uses names: `VOP NO MATCH` gives `NoMatch`, a name starting with `VOP CLOSE` gives `CloseMatch` with suggestion `Hans Muster`, `VOP UNAVAILABLE` gives `NotPossible`, and any other name gives `Match`.
    - A `Throwable` from a verifier gives `NotPossible`.
  - **The endpoint** `POST /api/v1/sepa/payee-checks` takes `{iban, name}` and returns `{success, data: {result, suggested_name}}`.
    - It sits in the same route group as the other SEPA routes (the SEPA switch), `auth:sanctum`, scope `write` and `throttle:30,1`.
    - An IBAN that is not valid gives 422 ERR_SEPA_001.
  - **In `send()`:** after screening and before the row, the payee is verified. If the result is not `Match` and `payeeCheckAccepted` is false, the payment is refused.
    - The refusal is `SepaPaymentRefused('ERR_SEPA_009', ['payee_check' => ['result' => …, 'suggested_name' => …]])`, and the controller passes the context to `ErrorResponse::make`.
    - The row's `metadata.payee_check` keeps `result`, `suggested_name`, `accepted` and `checked_at`.
  - ERR_SEPA_009 (422): "The payee's name does not match this IBAN. Check the name, or confirm that you want to send the payment anyway."

- [ ] **Step 1: Write the failing tests.**
  - **Matcher, as a dataset:**

    | Holder | Given | Result |
    |---|---|---|
    | `Jonas Jonaitis` | `jonas jonaitis` | match |
    | `Jonas Jonaitis` | `Jonaitis Jonas` | match |
    | `Žydrūnė Šimkutė` | `Zydrune Simkute` | match |
    | `UAB Saulės Vėjas` | `Saules Vejas` | match |
    | `John Smith` | `J. Smith` | close_match |
    | `Jonas Jonaitis` | `Jonas Jonaitys` | close_match |
    | `Jonas Jonaitis` | `Petras Petraitis` | no_match |

  - **Our own IBAN:**
    - A check of one of our IBANs with `Ona Onaite`, whose holder is `Ona Onaitė`, gives `match`.
    - With `Ona Onaitte` it gives `close_match` with `suggested_name` `Ona Onaitė`, and the response has no other keys. (Review Focus 5)
    - An IBAN with our bank code that we never allocated gives `not_possible` with 200. (Review Focus 5)
  - **The limit:** the 31st check within a minute gives 429. (Review Focus 5)
  - **Confirmation:**
    - Sending to `VOP NO MATCH` without `payee_check_accepted` gives 422 ERR_SEPA_009 with `error.payee_check.result` `no_match`, and no row or debit.
    - The same body with `payee_check_accepted: true` and a new key is created. Its `metadata.payee_check.accepted` is true.
    - `VOP UNAVAILABLE` needs the confirmation too.
    - A replay of an accepted payment's key returns the same payment without a new check.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Existing SEPA tests send to `Hans Muster`, which gives `Match`.
- [ ] **Step 4: Run them.** Expected: PASS. Also run `tests/Feature/Sepa` and `tests/Unit/Domain/Sepa`.
- [ ] **Step 5: Commit.** `feat(sepa): verification of payee, both ways`

### Task 5: Operator actions that change a payment

**Files:**
- Create:
  - `app/Domain/Sepa/Exceptions/SepaOperatorRefused.php` (`SepaRecallRefused` now extends it);
  - `app/Domain/Sepa/Services/SepaOperatorActions.php`;
  - `app/Domain/Sepa/Console/Commands/DecidePayment.php` (`sepa:decide {payment} {outcome} {--note=} {--operator-email=}`);
  - `ResendAnswer.php` (`sepa:resend-answer {exception} {--operator-email=}`).
- Modify: `SepaExceptionQueue::assertAdmin` (throws `SepaOperatorRefused`), and the existing commands, which now catch `SepaOperatorRefused`.
- Test: `tests/Feature/Sepa/OperatorActionsTest.php`

**Interfaces:**
- Produces:
  - **Deciding a payment:** `SepaOperatorActions::decide(SepaPayment $payment, string $outcome, User $operator, string $note): bool`. It needs an admin and a note of 1 to 2000 characters.
    - Outgoing `pending`, `submitted` or `unknown`:
      - `settled` moves the payment there. A pending payment goes through `submitted` first.
      - `rejected` moves it to `rejected` with reason `OPER`, then calls `ensureRefund`.
    - Incoming `received`:
      - `credited` books `sepa:in:{msg}:{e2e}` and then moves the payment to `credited`.
      - `rejected` moves it to `rejected` with reason `OPER` and books nothing.
    - Any other state or outcome throws `SepaOperatorRefused('This payment cannot be decided in its current state.')`.
    - It returns false when the conditional move lost a race.
    - **On success:** it writes the audit row `sepa.payment_decided` with the outcome and the note. It also resolves the payment's open cases of type `stuck_pending`, `unknown_overdue`, `answer_not_sent` and `statement_missing`, with that note.
  - **Resending an answer:** `SepaOperatorActions::resendAnswer(SepaException $case, User $operator): bool`. It needs an admin and a case of type `answer_not_sent` that is open.
    - **Instant payments:** a case for an instant payment throws `SepaOperatorRefused('An instant payment cannot be answered late. Decide the payment instead.')`.
    - **What it does:** it submits `details.xml` with the payment's scheme. On success it resolves the case with the note "The answer was sent again." and returns true.
    - **If the send fails:** a `TransportException` adds the error to the case note and returns false.
  - **Commands:** `sepa:decide` and `sepa:resend-answer` print plain results and exit with failure on a refusal.

- [ ] **Step 1: Write the failing tests:**
  - **A stuck outgoing payment:** a pending payment with a debit is decided `rejected`. It gets one refund, its open `stuck_pending` case is resolved, and an audit row is written. Deciding it again throws.
  - **An unknown instant payment:** decided `settled`, it is settled and gets no refund.
  - **An uncredited incoming instant payment** (answer outcome unknown): decided `credited`, it is credited once. Running it again throws, because the payment is no longer `received`.
  - **A non-admin** is refused, and an empty note is refused.
  - **`resendAnswer` on an SCT case:** with the transport failing, it returns false and keeps the case open with a note. With the transport working, it sends the stored XML to the simulator and resolves the case.
  - **`resendAnswer` on an instant case** throws.
  - **Commands:** `sepa:decide {uuid} rejected --note=… --operator-email={admin}` succeeds, and without `--note` it fails.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them.** Expected: PASS. Also run `tests/Feature/Sepa`.
- [ ] **Step 5: Commit.** `feat(sepa): operator actions to decide a payment and resend an answer`

### Task 6: Admin view

**Files:**
- Create:
  - `app/Filament/Admin/Resources/SepaPaymentResource.php` with `Pages/ListSepaPayments.php` and `Pages/ViewSepaPayment.php`;
  - `app/Filament/Admin/Resources/SepaExceptionResource.php` with `Pages/ListSepaExceptions.php`.
- Test: `tests/Feature/Filament/SepaAdminTest.php`

**Interfaces:**
- Consumes: `SepaRecallService::recallOutgoing` and `answerIncoming`, `SepaPaymentService::inquire`, `SepaOperatorActions::decide` and `resendAnswer`, `SepaExceptionQueue::resolve`.
- Produces:
  - **Both resources:**
    - They sit in the navigation group `Banking`, with the labels `SEPA payments` and `SEPA cases`.
    - They use `RespectsModuleVisibility`, and `canAccess()` is false while `sepa.enabled` is false.
    - Amounts are formatted with bcmath.
    - Every action catches `SepaOperatorRefused` and `TransportException` and shows the message as a danger notification.
  - **Payments list:**
    - **Columns:** short uuid, direction, scheme, status badge, amount, counterparty name, counterparty IBAN, created.
    - **Filters:** status, direction, scheme.
    - **Order:** newest first.
  - **Payment view:** the payment's fields, its metadata without the stored XML, and its event stream from `sepa_events` (version, from, to, reason, time).
  - **Payment actions:**
    - `recall`: settled outgoing only. It has a reason select with the six reasons.
    - `inquire`: unknown instant only.
    - `decide`: an outcome select limited to the payment's allowed outcomes, and a required note.
  - **Cases list:**
    - **Default filter:** open.
    - **Columns:** type, payment short uuid (linked to the view), opened, note.
  - **Case actions:**
    - `resolve`: a required note. It is hidden for `recall_received`.
    - `answerRecall`: `recall_received` only. It takes accept or refuse, and a reason when refusing.
    - `resendAnswer`: `answer_not_sent` for an SCT payment only.
    - `details`: a modal with the case details as formatted JSON.

- [ ] **Step 1: Write the failing tests** with Livewire, following `tests/Feature/Filament/MoneyRailActionsTest.php`, as an admin:
  - **Pages render:** the list shows a sent payment, and the view shows its event stream (`pending`, `submitted`, `settled`).
  - **`recall`** on a settled payment sends a camt.056 to the simulator.
  - **`decide`** `rejected` with a note on a stuck pending payment refunds it.
  - **The cases list** shows the open case and hides it after `resolve`.
  - **`answerRecall`** accepts a recall and returns the money.
  - **`recall` on a refused payment:** calling it on a payment already recalled shows a notification and changes nothing.
  - **SEPA off:** with `sepa.enabled` false, both pages answer 403.
  - **Non-admins:** a non-admin is redirected away from `/admin`, as today.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them.** Expected: PASS. Also run `tests/Feature/Filament/AdminPagesRenderTest.php` and `AdminHiddenItemsTest.php`.
- [ ] **Step 5: Commit.** `feat(sepa): admin view of payments and cases`

### Task 7: The payment rails router sends SEPA through the connector

**Files:**
- Modify:
  - `app/Domain/PaymentRails/Services/PaymentRailRouter.php`;
  - `app/Domain/PaymentRails/Routes/api.php`;
  - `graphql/payment-rails.graphql` (args `accountUuid: ID`, `idempotencyKey: String`, `payeeCheckAccepted: Boolean`);
  - `app/GraphQL/Mutations/PaymentRails/SendPaymentMutation.php`;
  - `app/Domain/Banking/Services/IntelligentRoutingService.php` (the SEPA Instant maximum);
  - `config/error_codes.php`.
- Delete: `app/Domain/Banking/Services/SepaCreditTransferService.php`, `tests/Unit/Domain/Banking/Services/SepaCreditTransferServiceTest.php`.
- Test: `tests/Feature/PaymentRails/SepaRailTest.php`, and update `tests/Unit/Domain/PaymentRails/Services/PaymentRailRouterTest.php`.

**Interfaces:**
- Produces:
  - **The new signature:** `PaymentRailRouter::route(…existing…, ?string $accountUuid = null, ?string $idempotencyKey = null, bool $payeeCheckAccepted = false)`. The constructor also takes `SepaPaymentService`, and the router loads the `User` by id.
  - **SEPA rails while `sepa.enabled`:** when the chosen rail is `SEPA` or `SEPA_INSTANT`, the router calls `SepaPaymentService::send()`.
    - The scheme follows the rail, and the creditor comes from `beneficiary.name`, `iban` and `bic`.
    - The result's `transaction_id` is the payment uuid, and `status` is the payment status.
    - A missing account or key throws `SepaPaymentRefused('ERR_SEPA_012')`.
  - **SEPA rails while it is off:** the existing fallback stays unchanged.
  - **Errors:** the REST route reads `account_uuid` (uuid), `payee_check_accepted` (boolean) and the `Idempotency-Key` header. It maps `SepaPaymentRefused` to `ErrorResponse::make($code, null, $context)`. The GraphQL mutation turns it into a client-safe error with the message.
  - **Status lookup:** `getTransactionStatus()` also finds the user's own `SepaPayment` by uuid.
    - Direction maps `outgoing` to `debit` and `incoming` to `credit`.
    - `external_id` is the end-to-end id and `completed_at` is `settled_at`.
  - **The instant maximum:** in `IntelligentRoutingService`, SEPA Instant's maximum is `sepa.instant.max_amount` when that is a valid amount. Otherwise it is SEPA's maximum, because the 2025 scheme sets no cap. The fixed `100000.0` goes.
  - ERR_SEPA_012 (422): "A SEPA payment needs the account to pay from and an Idempotency-Key header."

- [ ] **Step 1: Write the failing tests:**
  - **REST, normal urgency:** `POST /api/v1/payment-rails/send` for country `DE` with `account_uuid`, `Idempotency-Key` and an IBAN creates a `SepaPayment`. It debits the account, and `transaction_id` equals the payment uuid.
  - **REST, instant urgency:** gives scheme `sct_inst` and status `settled`.
  - **Missing key:** without `Idempotency-Key` the answer is 422 ERR_SEPA_012 with no row.
  - **SEPA off:** the old fallback row is still created.
  - **Status lookup:** `GET /api/v1/payment-rails/transactions/{uuid}` returns the SEPA payment for its owner and 404 for another user.
  - **GraphQL:** `paymentRailsSend` with `accountUuid` and `idempotencyKey` creates the payment.
  - **The routing rule:** an instant payment of 150000.00 euros is routed to `SEPA_INSTANT` when there is no cap of our own, and to `SEPA` with a cap of 100000.00.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement, delete the old service and its test, and update `PaymentRailRouterTest`.** It builds the router with the new constructor.
- [ ] **Step 4: Run them.** Expected: PASS. Also run `tests/Unit/Domain/PaymentRails`, `tests/Unit/Domain/Banking` and `tests/Feature/Sepa`.
- [ ] **Step 5: Commit.** `feat(sepa): payment rails router sends SEPA through the connector`

### Task 8: Production checks, settings and documents

**Files:**
- Modify:
  - `app/Console/Commands/OpsVerifyEnvCommand.php`: `checkSepaTransport` also reports `sepa.vop` and `sepa.screening`. In production, with SEPA on, a `simulated` provider is a FAIL with a plain message.
  - `.env.example`, `.env.production.example` and `.env.zelta.example`: add `SEPA_VOP_PROVIDER` and `SEPA_SCREENING_PROVIDER`, with a comment each.
  - `CHANGELOG.md`, `CLAUDE.md` (SEPA section: the new commands, the reconciliation, the screening and name-check switches, and the pitfalls).
  - `storage/api-docs/api-docs.json`: generate it with `APP_URL=http://localhost php artisan l5-swagger:generate` after the OpenAPI attributes on the new endpoint and fields.
- Test: extend `tests/Feature/Sepa/SepaConfigTest.php`, which already tests the SEPA check of `ops:verify-env`.

**Interfaces:**
- None new.

- [ ] **Step 1: Write the failing tests.** In production with SEPA on, `SEPA_TRANSPORT=centrolink` and `SEPA_VOP_PROVIDER=simulated` give a FAIL on `sepa.vop`. `SEPA_SCREENING_PROVIDER=simulated` gives a FAIL on `sepa.screening`. Outside production both are PASS with a note.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement the checks, the settings, the docs and the API docs.** The CHANGELOG says plainly that:
  - the work is tested only against the simulator;
  - a screening hit on an incoming payment rejects it;
  - a company whose law requires freezing must replace that step.
- [ ] **Step 4: Run the checks.** Expected:
  - PHPStan has no errors.
  - `php-cs-fixer --dry-run` and `phpcs` on the changed files are clean.
  - `tests/Feature/Sepa`, `tests/Unit/Domain/Sepa`, `tests/Unit/Domain/ISO20022`, `tests/Feature/Filament`, `tests/Feature/PaymentRails`, `tests/Unit/Domain/PaymentRails` and `tests/Feature/Compliance` pass.
- [ ] **Step 5: Commit.** `feat(sepa): production checks and docs for plan 3`
