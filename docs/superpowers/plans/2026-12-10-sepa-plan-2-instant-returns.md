# SEPA connector, plan 2: instant payments, returns, recalls and the exception queue

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Customers can send and receive SEPA instant payments, which are answered within 10 seconds or else stay "unknown" until a status inquiry decides. Payments that come back are refunded once: rejections, returns (pacs.004) and accepted recalls (camt.056 and camt.029). Every state change is pushed to the user. Anything that needs a person lands in an operator exception queue.

**Architecture:** This plan builds on plan 1 (PR #1415): `app/Domain/Sepa`, `SepaPayment` with `moveTo()`, `SepaPaymentService`, `SepaInboundHandler`, `SimulatorTransport` and the ledger references `sepa:out:{uuid}`, `sepa:out:{uuid}:refund` and `sepa:in:{msg}:{e2e}`. Three new ISO 20022 value objects are added: pacs.028, camt.056 and camt.029. A `SepaException` table holds the cases for operators, who work them through artisan commands (the admin view comes in plan 3).

**Tech Stack:** PHP 8.4, Laravel 12, Pest, the ISO20022 module, `LedgerPostingService`, Laravel broadcasting, bcmath.

**Spec:** `docs/superpowers/specs/2026-12-10-sepa-centrolink-connector-design.md`

**Later plans:**
- **Plan 3:** daily reconciliation against camt.053, Verification of Payee, the screening interface on both paths, the admin views (payments, exception queue, manual recall button), and moving `PaymentRailRouter` and the old `SepaCreditTransferService` callers to the connector.
- **Plan 4:** the demo pages and the public pages.

## Global Constraints

- Everything stays off by default (`SEPA_ENABLED=false`). The simulator never runs in production. The transport binding in production is always `CentrolinkTransport`.
- Money moves only through `LedgerPostingService`, one stable reference per operation, never inside `DB::transaction()` on the default connection. **An outgoing payment has exactly one refund reference, `sepa:out:{uuid}:refund`, whether it comes back by rejection, return or recall.** A returned incoming payment is debited with `sepa:in:{msg}:{e2e}:return`.
- **Instant amount limit:** the 2025 SCT Inst rulebook (in force since 5 October 2025) has no scheme-wide maximum amount. The field allows up to 999,999,999.99 euros. A participant may set its own cap with `SEPA_INSTANT_MAX_AMOUNT`, a decimal string where empty means no cap of our own.
- **Instant time limit:** 10 seconds (`SEPA_INSTANT_TIMEOUT_SECONDS=10`). If an instant payment has no final status after the limit plus a grace of 5 seconds, it moves to `unknown`, and a pacs.028 is sent. It is never shown as failed while it may still settle (an anti-goal in the spec).
- The incoming instant path never waits in the job queue. It is handled in the same call that delivers it.
- Message versions: pacs.028.001.03, camt.056.001.08, camt.029.001.09 and pacs.004.001.09 (existing). All text in built XML is escaped. External XML is parsed with `LIBXML_NONET`.
- Every state change of a `SepaPayment` sends `sepa.payment.updated` on `private-user.{userId}`. The payload has the same shape as the API payment JSON and never contains metadata.
- Commits: `feat(sepa): …`, ending with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Tests pass `['read', 'write', 'delete']` to `Sanctum::actingAs()`. User-facing text is plain, in full sentences (CLAUDE.md).

## Review Focus

1. **A return (pacs.004) arrives for a payment that was already refunded after a rejection, or two returns arrive.** The single refund reference must keep it to one refund. Task 5 tests a duplicate return and a return after a rejection.
2. **An instant answer arrives after the payment moved to `unknown`, or the pacs.028 answer and a late pacs.002 both arrive.** `unknown` must move to the final state once, and only one refund may be booked. Task 4 tests a late ACSC and a late RJCT after `unknown`.
3. **The operator accepts a recall of money the customer has already spent.** The return must not make the balance negative. The case stays open with the reason "not enough money" and no message is sent. Task 6 tests it.
4. **An exception is resolved twice, or by a non-admin.** The second resolution changes nothing, and a non-admin is refused. Task 7 tests both.
5. **An instant payment above `SEPA_INSTANT_MAX_AMOUNT`.** It is refused with 422 before any row or debit. Task 3 tests 100.01 against a cap of 100.00.

---

### Task 1: ISO 20022 messages pacs.028, camt.056 and camt.029

**Files:**
- Create: `app/Domain/ISO20022/ValueObjects/Pacs028.php`, `Camt056.php`, `Camt029.php`
- Modify: `app/Domain/ISO20022/Services/MessageRegistry.php` (namespaces and DTO map), `app/Domain/ISO20022/Services/MessageParser.php` (three parsers), `app/Domain/ISO20022/ValueObjects/Pacs004.php` (escape text, as Pacs008 and Pacs002 now do)
- Test: `tests/Unit/Domain/ISO20022/ValueObjects/InvestigationMessagesTest.php`

**Interfaces:**
- Produces:
  - `Pacs028(messageId, creationDateTime, originalMessageId, originalMessageType, originalEndToEndId, originalUetr)`. It is the FIToFIPmtStsReq, namespace `urn:iso:std:iso:20022:tech:xsd:pacs.028.001.03`.
  - `Camt056(messageId, creationDateTime, caseId, originalMessageId, originalMessageType, originalEndToEndId, originalUetr, amount, currency, reasonCode, ?reasonInfo)`. It is the FIToFIPmtCxlReq, namespace `…camt.056.001.08`. `reasonCode` is one of `DUPL`, `TECH`, `FRAD`, `AC03`, `AM09`, `CUST`.
  - `Camt029(messageId, creationDateTime, caseId, originalMessageId, originalEndToEndId, status, ?reasonCode)`. It is the RsltnOfInvstgtn, namespace `…camt.029.001.09`. `status` is `RJCR` (refused) or `CNCL` (accepted). `reasonCode` holds the refusal reason, for example `LEGL`, `CUST`, `AC04`, `NOOR` or `ARDT`.
  - Each has `toXml()`, `toArray()` and `fromArray()`. `MessageParser::parseXml()` returns them.

- [ ] **Step 1: Write the failing tests.**
  - Each of the three messages survives a round trip through `MessageParser::parseXml()`, with `&`, `<` and `"` in the text fields.
  - `MessageRegistry::detectMessageType()` gives `pacs.028`, `camt.056` and `camt.029`.
  - A Pacs004 with `returnReasonInfo` `Closed & gone` round-trips.
- [ ] **Step 2: Run them.** Expected: FAIL (classes missing).
- [ ] **Step 3: Implement the three value objects, the registry entries, the parsers and the Pacs004 escaping.**
- [ ] **Step 4: Run them.** Expected: PASS. Also run `tests/Unit/Domain/ISO20022`.
- [ ] **Step 5: Commit.** `feat(iso20022): pacs.028, camt.056 and camt.029`

### Task 2: New states, the payment event stream and state-change events

**Event sourcing (owner's note, 2026-12-10):** each payment gets its own event stream in our Spatie event store. `SepaPaymentAggregate` (aggregate uuid = the payment uuid) records `SepaPaymentStatusChanged(paymentUuid, from, to, reasonCode, occurredAt)` into its own table `sepa_events` (repository `SepaEventRepository`, model `SepaEvent` extending the plain `EloquentStoredEvent`, default connection, never the tenant base class). The creation of a row records the first event (from null). `moveTo()` writes the conditional row update and the event in one `DB::transaction()` on the default connection (no ledger call and no tenant model inside it), so the row and the stream never disagree. The `sepa_payments` row stays the read model used for queries and the conditional update. Event aliases are registered in `config/event-sourcing.php` `event_class_map` (`sepa_payment_status_changed`, and later `sepa_recall_requested`, `sepa_recall_answered`). Tasks 6 and 7 record recall and resolution facts on the same stream.

**Files:**
- Modify: `app/Domain/Sepa/Enums/SepaPaymentStatus.php`, `app/Domain/Sepa/Models/SepaPayment.php`
- Create: migration `sepa_events` (same columns as `mobile_events`, unique (`aggregate_uuid`, `aggregate_version`)), `app/Domain/Sepa/Aggregates/SepaPaymentAggregate.php`, `app/Domain/Sepa/Events/SepaPaymentStatusChanged.php` (`ShouldBeStored`), `app/Domain/Sepa/Models/SepaEvent.php`, `app/Domain/Sepa/Repositories/SepaEventRepository.php`, `app/Domain/Sepa/Events/SepaPaymentUpdated.php` (broadcast), `app/Domain/Sepa/Support/SepaPaymentPresenter.php` (the one payment JSON shape, moved out of `SepaPaymentController::present()`)
- Test: `tests/Unit/Domain/Sepa/SepaPaymentStatusTest.php` (extend), `tests/Feature/Sepa/SepaPaymentEventsTest.php`

**Interfaces:**
- Produces:
  - **New states:** `Unknown` (`unknown`), `Returned` (`returned`).
  - **New moves:** submitted → unknown; unknown → settled | rejected; settled → returned; credited → returned.
  - `isFinal()`: only rejected and returned are final, because a settled or credited payment can still be returned. The docblock says so.
  - `SepaPaymentPresenter::toArray(SepaPayment): array`, used by the controller, the event and GDPR export.
  - `SepaPaymentUpdated(SepaPayment $payment)` implements `ShouldBroadcast`: channel `private-user.{user_id}` (`new PrivateChannel("user.{$id}")`), `broadcastAs()` returns `sepa.payment.updated`, and `broadcastWith()` returns the presenter array. Nothing is sent when `user_id` is null.
  - `SepaPayment::moveTo()` dispatches the event after a successful conditional update.

- [ ] **Step 1: Write the failing tests.**
  - The new moves are allowed. Settled → rejected is still refused. Unknown → submitted is refused.
  - `Event::fake([SepaPaymentUpdated::class])`. A successful `moveTo` dispatches once with the new status. A lost race (stale model) dispatches nothing.
  - The broadcast payload has no `metadata` and no `idempotency_key`.
  - Sending a payment that settles leaves a stream in `sepa_events` with `null→pending`, `pending→submitted`, `submitted→settled`, in that order, with aggregate versions 1, 2 and 3. A lost race records no event.
  - If recording the event throws, the row keeps its old status (the transaction rolls back).
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** The controller uses the presenter (no change in the JSON).
- [ ] **Step 4: Run them, and all of `tests/Feature/Sepa`.** Expected: PASS.
- [ ] **Step 5: Commit.** `feat(sepa): returned and unknown states, state-change events`

### Task 3: Sending instant payments

**Files:**
- Modify: `config/sepa.php` (`instant.max_amount`, `instant.timeout_seconds`, `instant.grace_seconds` = 5), `.env.example` files, `app/Domain/Sepa/DataObjects/OutgoingPayment.php` (add `SepaScheme $scheme = SepaScheme::Sct`), `app/Domain/Sepa/Services/SepaPaymentService.php`, `app/Domain/ISO20022/ValueObjects/Pacs008.php` (optional `localInstrument`, written as `PmtTpInf/LclInstrm/Cd`, read back by the parser), `app/Domain/Sepa/Transport/SimulatorTransport.php`
- Test: `tests/Feature/Sepa/SendInstantPaymentTest.php`

**Interfaces:**
- Consumes: `SepaPaymentStatus::Unknown` (Task 2).
- Produces:
  - `send()` stores the scheme on the row. For `SctInst` it writes `localInstrument: 'INST'` on the pacs.008 and sets `metadata.instant_deadline_at`, which is `submitted_at` plus the timeout.
  - **Simulator:** `submit()` with `SctInst` answers in the same call. It stores its pacs.002 and hands it straight to the sink, with no cycle. A creditor named `TIMEOUT` gets no answer, so a test can drive the unknown path. The simulator answers a later pacs.028 for that payment with ACSC.
  - Error `ERR_SEPA_008` (422): "This amount is above the limit for instant payments." It is used when the amount is above `SEPA_INSTANT_MAX_AMOUNT`.

- [ ] **Step 1: Write the failing tests.**
  - Sending 25.00 as `SctInst` with the simulator returns the payment already `settled` (the answer came in the same call). The pacs.008 has `LclInstrm` `INST`.
  - `REJECT AM04` as `SctInst` returns `rejected`, and the balance is back.
  - With `SEPA_INSTANT_MAX_AMOUNT=100.00`, sending 100.01 gives `ERR_SEPA_008`, with no row and no debit. Sending 100.00 works.
  - `TIMEOUT` as `SctInst` returns `submitted`, with `metadata.instant_deadline_at` set.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them, and all of `tests/Feature/Sepa`.** Expected: PASS.
- [ ] **Step 5: Commit.** `feat(sepa): send instant payments`

### Task 4: Instant time limit and the status inquiry (pacs.028)

**Files:**
- Create: `app/Domain/Sepa/Console/Commands/CheckInstantDeadlines.php` (`sepa:instant-deadlines`, scheduled every minute in `routes/console.php`, returns at once while SEPA is off)
- Modify: `SepaPaymentService` (`markUnknown()`, `applyStatus()` accepts `unknown` as a source state), `SepaInboundHandler` (no change expected; the pacs.002 for a pacs.028 names the original message), `SimulatorTransport` (answers pacs.028)
- Test: `tests/Feature/Sepa/InstantDeadlineTest.php`

**Interfaces:**
- Produces:
  - `SepaPaymentService->markUnknown(SepaPayment $p): bool` moves submitted → unknown and submits a `Pacs028` for it. A transport failure is logged; the next run asks again for unknown payments whose last inquiry (`metadata.last_inquiry_at`) is older than 60 seconds.
  - The command moves every `SctInst` payment that is still `submitted` after `instant_deadline_at` plus the grace time.

- [ ] **Step 1: Write the failing tests** (use `travel()` with the array cache store).
  - A `TIMEOUT` payment 16 seconds after sending: the command moves it to `unknown` and stores one pacs.028. One simulator cycle answers it, and the payment becomes `settled`, with no refund.
  - A late ACSC pacs.002 for an `unknown` payment settles it. A late RJCT refunds it once. A second RJCT books nothing.
  - A payment 9 seconds after sending is left alone.
  - An `Sct` payment is never moved to `unknown`.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them.** Expected: PASS.
- [ ] **Step 5: Commit.** `feat(sepa): instant time limit and status inquiry`

### Task 5: Returns and receiving instant payments

**Files:**
- Modify: `SepaInboundHandler` (pacs.004 for our outgoing payments, and the scheme of incoming pacs.008 from `LclInstrm`), `SepaPaymentService` (`applyReturn()`), `SimulatorTransport` (`deliverIncoming(..., SepaScheme $scheme = Sct)` delivers an instant payment in the same call; a creditor named `RETURN <code>` is settled and then returned with a pacs.004 in the next cycle)
- Test: `tests/Feature/Sepa/ReturnsTest.php`, `tests/Feature/Sepa/ReceiveInstantPaymentTest.php`

**Interfaces:**
- Produces: `SepaPaymentService->applyReturn(string $originalMessageId, string $originalEndToEndId, int $returnedCents, string $reasonCode): void`. It moves settled → returned, stores the `reason_code`, and posts the refund with the single refund reference. A returned amount different from the payment's amount opens an exception (`return_amount_mismatch`, Task 7) and books nothing.

- [ ] **Step 1: Write the failing tests.**
  - `RETURN AC04`: after two cycles the payment is `returned`, the reason is `AC04`, and the balance is back.
  - The same pacs.004 handled twice books one refund.
  - A pacs.004 for a payment that was rejected and refunded books nothing more.
  - A pacs.004 with a different amount books nothing and opens one exception.
  - `deliverIncoming(..., SepaScheme::SctInst)` credits within the same call (no cycle). The row has scheme `sct_inst`, and its ACSC answer is already stored.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Task 7's exception table is needed here. Create the table and model in this task if Task 7 is not done yet, and record that as a ruling.
- [ ] **Step 4: Run them.** Expected: PASS.
- [ ] **Step 5: Commit.** `feat(sepa): returns and incoming instant payments`

### Task 6: Recalls (camt.056 and camt.029)

**Files:**
- Create: `app/Domain/Sepa/Services/SepaRecallService.php`, `app/Domain/Sepa/Console/Commands/RecallPayment.php` (`sepa:recall {payment} {--reason=} {--operator-email=}`), `app/Domain/Sepa/Console/Commands/AnswerRecall.php` (`sepa:answer-recall {exception} accept|refuse {--reason=} {--operator-email=}`)
- Modify: `SepaInboundHandler` (camt.056 for our incoming payments, camt.029 for our recalls), `SimulatorTransport` (answers our camt.056 with a pacs.004, or with a camt.029 `RJCR` `NOOR` when the creditor name starts with `REFUSE RECALL`; it can also send a camt.056 for an incoming payment through `recallIncoming(SepaPayment)`)
- Test: `tests/Feature/Sepa/RecallTest.php`

**Interfaces:**
- Consumes: `applyReturn()` (Task 5), `SepaException` (Task 7 or Task 5's ruling).
- Produces:
  - `SepaRecallService->recallOutgoing(SepaPayment $p, string $reasonCode, User $operator): void`. Only settled outgoing payments can be recalled. It sends a camt.056 with case id `FAE-RCL-{uuid}`, records `metadata.recall` (case, reason, operator id, time) and writes an audit row `sepa.recall_requested`. A second recall of the same payment is refused.
  - **camt.029 answers:** an `RJCR` answer records `metadata.recall.outcome = refused`, and the payment stays settled. A `CNCL` answer only records the outcome; the money comes with the pacs.004.
  - **Incoming camt.056** for a credited incoming payment opens an exception `recall_received` that keeps the case data. Nothing moves automatically (spec decision).
  - `SepaRecallService->answerIncoming(SepaException $case, bool $accept, ?string $reasonCode, User $operator): void`:
    - **Accept:** debits the customer with `sepa:in:{msg}:{e2e}:return`, sends a pacs.004 (reason `FOCR`), and moves the payment credited → returned.
    - **Accept with too little money** (`InsufficientFunds`): books and sends nothing. The case stays open with the note "There is not enough money in the account to return this payment."
    - **Refuse:** sends a camt.029 `RJCR` with the reason (default `CUST`).
    - Both resolve the case and write an audit row (`sepa.recall_answered`).
  - The operator must have the admin role (the same check as `user:block`).

- [ ] **Step 1: Write the failing tests.**
  - Recalling a settled outgoing payment: the simulator answers with a pacs.004. The payment becomes `returned`, the balance is back, and there is one audit row.
  - Recalling a payment to `REFUSE RECALL Ltd`: after the answer, `metadata.recall.outcome` is `refused`, and the payment is still `settled`.
  - Recalling a `submitted` payment is refused. A second recall of the same payment is refused.
  - An incoming camt.056 opens one exception. Accepting it with enough money debits once, sends one pacs.004 and returns the payment. Accepting it again changes nothing.
  - Accepting while the customer has spent the money: no debit, no message, and the case stays open with the note.
  - Refusing sends one camt.029 `RJCR`.
  - A non-admin operator is refused.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them.** Expected: PASS.
- [ ] **Step 5: Commit.** `feat(sepa): recalls`

### Task 7: The operator exception queue

**Files:**
- Create: migration `sepa_exceptions` (id, uuid, type, sepa_payment_id nullable, status `open|resolved`, details json, note nullable, resolved_by nullable, resolved_at nullable, timestamps, unique (`type`, `sepa_payment_id`) for one open case per kind and payment), `app/Domain/Sepa/Models/SepaException.php`, `app/Domain/Sepa/Services/SepaExceptionQueue.php`, `app/Domain/Sepa/Console/Commands/ScanExceptions.php` (`sepa:scan-exceptions`, every five minutes), `app/Domain/Sepa/Console/Commands/ListExceptions.php` (`sepa:exceptions {--all}`), `app/Domain/Sepa/Console/Commands/ResolveException.php` (`sepa:resolve-exception {exception} {--note=} {--operator-email=}`)
- Modify: `SepaInboundHandler` (a failed status answer opens `answer_not_sent` with the answer XML in `details.xml`), `config/sepa.php` (`exceptions.stuck_pending_minutes` = 15, `exceptions.unknown_hours` = 1)
- Test: `tests/Feature/Sepa/ExceptionQueueTest.php`

**Interfaces:**
- Produces:
  - `SepaExceptionQueue->open(string $type, ?SepaPayment $payment, array $details): SepaException`. It is idempotent per (type, payment): an open case is returned instead of a second one.
  - `resolve(SepaException $case, User $operator, string $note): bool`. It returns false when the case is already resolved. An audit row is written with `sepa.exception_resolved`.
  - **Types:** `stuck_pending`, `refund_missing`, `unknown_overdue`, `recall_received`, `return_amount_mismatch` and `answer_not_sent`.
  - **The scan** (the review carry-overs from plan 1):
    - **Stuck pending:** an outgoing payment still `pending` after `stuck_pending_minutes` whose debit is booked (`LedgerPostingService::find("sepa:out:{uuid}")` is not null) opens `stuck_pending`. It is never resent automatically.
    - **Missing refund:** an outgoing payment that is `rejected` or `returned` with no refund posting gets its refund booked by the scan. The refund is safe to book because the reference makes it happen once. The case `refund_missing` is opened only if that booking fails.
    - **Unknown too long:** an instant payment that is `unknown` for longer than `unknown_hours` opens `unknown_overdue`.

- [ ] **Step 1: Write the failing tests.**
  - A pending payment with a booked debit, 16 minutes old: one `stuck_pending` case. A second scan opens no second case.
  - A pending payment 14 minutes old: no case.
  - A rejected payment with no refund: the scan books the refund, the balance is back, and no case is opened.
  - An instant payment `unknown` for 61 minutes: one `unknown_overdue` case.
  - A failed status answer to an incoming payment opens `answer_not_sent` with the XML.
  - Resolving twice: the second time returns false. A non-admin operator is refused.
  - `sepa:exceptions` lists open cases without IBANs or names (case id, type, payment id, age).
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them, and all of `tests/Feature/Sepa`.** Expected: PASS.
- [ ] **Step 5: Commit.** `feat(sepa): operator exception queue`

### Task 8: API, documentation and GDPR

**Files:**
- Modify: `app/Http/Controllers/Api/Sepa/SepaPaymentController.php` (accept `scheme`: `sct` or `sct_inst`, default `sct`), `config/error_codes.php` (`ERR_SEPA_008`), `app/Domain/Compliance/Services/GdprService.php` (`sepa_exceptions` in the excluded list with a reason; the export uses the presenter), `storage/api-docs/api-docs.json` (regenerate with `APP_URL=http://localhost php artisan l5-swagger:generate`), `CHANGELOG.md`, `CLAUDE.md` (a short SEPA section: switches, commands, the pitfalls of this plan)
- Test: `tests/Feature/Sepa/SepaApiTest.php` (extend)

- [ ] **Step 1: Write the failing tests.**
  - POST with `scheme` `sct_inst` returns 201 with `status` `settled` and `scheme` `sct_inst`.
  - `scheme` `foo` returns 422.
  - The list shows `returned` and `unknown` payments with their `reason_code`.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Then run `XDEBUG_MODE=off vendor/bin/phpstan analyse --memory-limit=2G`, `./vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.php` and `./vendor/bin/phpcs --standard=PSR12` on the changed files, including the tests (CI checks the tests with PHPCS too).
- [ ] **Step 4: Run `tests/Feature/Sepa`, `tests/Unit/Domain/Sepa`, `tests/Unit/Domain/ISO20022` and `tests/Feature/Compliance`.** Expected: PASS.
- [ ] **Step 5: Commit.** `feat(sepa): instant payments in the API, docs and GDPR`. The CHANGELOG entry says plainly that instant payments, returns and recalls work against the simulator only.
