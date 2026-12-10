# SEPA connector, plan 1: IBANs and ordinary credit transfers through a CENTROlink simulator

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A FinAegis account gets a Lithuanian IBAN, can send a SEPA credit transfer to any SEPA IBAN, and can receive one. Both settle against a simulator of CENTROlink, and every money movement goes through the ledger exactly once.

**Architecture:** There is a new domain module, `app/Domain/Sepa`. It builds and reads messages with the existing `app/Domain/ISO20022` value objects. It talks to the payment system only through a `SepaTransport` interface, which has two implementations: `SimulatorTransport` (works) and `CentrolinkTransport` (refuses with a clear "not configured" error). Customer money moves only through `LedgerPostingService`. Payments live in `sepa_payments` with a small state machine.

**Tech Stack:** PHP 8.4, Laravel 12, Pest, the existing ISO20022 module, `LedgerPostingService`, bcmath.

**Spec:** `docs/superpowers/specs/2026-12-10-sepa-centrolink-connector-design.md`

**Later plans (same spec, written when this one is merged):**
- **Plan 2:** payment state-change events for the app and the web, instant payments within 10 seconds, status inquiry (pacs.028), returns (pacs.004), recalls (camt.056 and camt.029), and the operator exception queue.
- **Plan 3:** daily reconciliation against camt.053, Verification of Payee with a simulated directory, the screening interface, and the admin views.
- **Plan 4:** the demo. The wallet pages `withdraw-bank` and `deposit-bank` move to the connector, and an "other bank" page lets a visitor send money in. Then the public pages are updated.

## Global Constraints

- Everything is off by default: `SEPA_ENABLED=false`. The demo turns it on with `SEPA_TRANSPORT=simulator`.
- `ops:verify-env` FAILs a production setup with `SEPA_ENABLED=true` and `SEPA_TRANSPORT=simulator`.
- Only euros. Amounts are integer cents in storage, and the API takes a decimal string with at most two decimals. Money uses bcmath and never floats.
- Change custodial balances only through `LedgerPostingService`, with a stable reference per operation. Never inside a `DB::transaction()` on the default connection.
- IBANs follow ISO 13616 with the mod-97 check. Our own IBANs are Lithuanian: `LT`, two check digits, the five-digit `SEPA_BANK_CODE`, then an eleven-digit account number.
- Messages use the versions the European Payments Council uses: pacs.008.001.08 and pacs.002.001.10.
- The simulator class must refuse to run when `app()->environment('production')`.
- Commits: `feat(sepa): …`, ending with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Tests pass `['read', 'write', 'delete']` to `Sanctum::actingAs()`.
- User-facing text follows the writing rules in CLAUDE.md: plain, full sentences.

## Review Focus

1. **A pacs.002 rejection arrives twice, or after the payment settled.** The refund must be booked once, and a settled payment must not move back. Task 5 tests a repeated rejection.
2. **The same incoming pacs.008 is delivered twice.** The account must be credited once. Task 6 tests a duplicate delivery.
3. **An incoming payment to an IBAN we do not know, or to a frozen account.** It must be rejected with a reason code (AC01 or AC06), and no money may be booked. Task 6 tests both.
4. **The transport fails after the customer was debited.** If the message was surely not sent, the money comes back. If the outcome is unclear, the payment stays `submitted`. Task 5 tests both.
5. **Amounts like `0`, `-1`, `1.005`, `10.1`, or above the balance.** Zero, negative and three-decimal amounts are refused with 422. `10.1` means 10.10 euros. An amount above the balance is refused without a message being sent. Task 7 tests these.

---

### Task 1: Module, configuration and the production check

**Files:**
- Create: `app/Domain/Sepa/module.json` (copy the shape of `app/Domain/PaymentRails/module.json`; name `finaegis/sepa`), `config/sepa.php`
- Modify: `app/Console/Commands/OpsVerifyEnvCommand.php` (new `checkSepaTransport()`, called next to `checkPrivacyProviders()`), `.env.production.example`, `.env.zelta.example`, `.env.example`
- Test: `tests/Feature/Sepa/SepaConfigTest.php`

**Interfaces:**
- Produces: `config('sepa.enabled')` bool, `config('sepa.transport')` `'simulator'|'centrolink'`, `config('sepa.participant_bic')` string, `config('sepa.bank_code')` 5-digit string, `config('sepa.simulator.counterparty_bic')` string (the BIC of the simulated other bank, default `SIMULTXXXXX`).

- [ ] **Step 1: Write the failing tests**

```php
it('is off by default', fn () => expect(config('sepa.enabled'))->toBeFalse());

it('fails the production gate with the simulator', function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator']);
    $this->app->detectEnvironment(fn () => 'production');
    $this->artisan('ops:verify-env --json')->assertExitCode(1);
    // and the JSON names the check 'sepa.transport' with status FAIL
});

it('skips the check while SEPA is off', /* sepa.transport check is SKIP */);
```

- [ ] **Step 2: Run them.** `./vendor/bin/pest tests/Feature/Sepa/SepaConfigTest.php`. Expected: FAIL, because `config('sepa.enabled')` is null and there is no `sepa.transport` check.
- [ ] **Step 3: Implement it.** Add `config/sepa.php` with `SEPA_ENABLED` (false), `SEPA_TRANSPORT` (`simulator`), `SEPA_PARTICIPANT_BIC` (empty), `SEPA_BANK_CODE` (empty) and `SEPA_SIMULATOR_COUNTERPARTY_BIC` (`SIMULTXXXXX`). Add `checkSepaTransport()`:
  - FAIL when it is on and uses the simulator in production;
  - FAIL when it is on and the BIC or bank code is missing;
  - otherwise SKIP while off and PASS while on.

  Put the keys in all three env examples, with a one-line comment, and keep `SEPA_ENABLED=false` in each.
- [ ] **Step 4: Run them.** Expected: PASS.
- [ ] **Step 5: Commit.** `feat(sepa): module, configuration and production check`

### Task 2: IBAN value object and our account IBANs

**Files:**
- Create:
  - `app/Domain/Sepa/ValueObjects/Iban.php`
  - `app/Domain/Sepa/Models/SepaAccountIban.php`
  - `app/Domain/Sepa/Services/IbanAllocator.php`
  - migration `create_sepa_account_ibans_table`, with `id`, `account_uuid` (unique), `iban` (unique, nullable until computed) and timestamps
- Test: `tests/Unit/Domain/Sepa/IbanTest.php`, `tests/Feature/Sepa/IbanAllocatorTest.php`

**Interfaces:**
- Produces:
  - `Iban::fromString(string $raw): Iban` throws `InvalidArgumentException`. It takes off spaces and makes letters upper case.
  - `Iban::lithuanian(string $bankCode, string $accountNumber): Iban` computes the check digits.
  - `Iban->value(): string`, `Iban->country(): string` and `Iban::isSepaCountry(string $cc): bool`, from a constant list of SEPA country codes.
  - `IbanAllocator->forAccount(Account $account): Iban` is idempotent and returns the same IBAN on every call.
  - `IbanAllocator->accountFor(Iban $iban): ?Account`.

- [ ] **Step 1: Write the failing tests.**
  - `Iban::fromString('LT12 1000 0111 0100 1000')->value()` is `'LT121000011101001000'`, a valid Lithuanian example IBAN.
  - `'LT121000011101001001'` throws, because the check digits are wrong.
  - `'XX00…'` and an empty string throw.
  - `Iban::lithuanian('12345', '00000000001')` passes `fromString` on its own value.
  - `forAccount()` called twice gives one row and the same IBAN.
  - Two accounts get different IBANs.
  - `accountFor()` finds the account and returns null for a foreign IBAN.
- [ ] **Step 2: Run them.** Expected: FAIL, because the class is missing.
- [ ] **Step 3: Implement it.** The mod-97 check moves the first four characters to the end, maps letters A=10 to Z=35, and the result mod 97 must be 1. Use `bcmod` on the digit string. The account number is the row id padded with zeros to 11 digits: insert the row, then set the IBAN. The bank code comes from `config('sepa.bank_code')`.
- [ ] **Step 4: Run them.** Expected: PASS.
- [ ] **Step 5: Commit.** `feat(sepa): IBANs for FinAegis accounts`

### Task 3: Payments table and state machine

**Files:**
- Create:
  - `app/Domain/Sepa/Enums/SepaDirection.php` (`outgoing`, `incoming`)
  - `app/Domain/Sepa/Enums/SepaScheme.php` (`sct`, `sct_inst`)
  - `app/Domain/Sepa/Enums/SepaPaymentStatus.php`
  - `app/Domain/Sepa/Models/SepaPayment.php`
  - migration `create_sepa_payments_table`
- Test: `tests/Unit/Domain/Sepa/SepaPaymentStatusTest.php`

**Interfaces:**
- Produces: `SepaPaymentStatus` cases `pending`, `submitted`, `settled`, `rejected`, `received`, `credited`. Also `canMoveTo(self $next): bool`, with these moves only:
  - pending to submitted, or pending to rejected;
  - submitted to settled, or submitted to rejected;
  - received to credited, or received to rejected.

  `isFinal(): bool` is true for settled, rejected and credited.
- Produces: `sepa_payments` has these columns:
  - `uuid`, `direction`, `scheme`, `status`;
  - `account_uuid` and `user_id` (nullable for an incoming payment we reject);
  - `amount_cents` (unsigned bigint) and `currency` (char 3, `EUR`);
  - `debtor_name`, `debtor_iban`, `creditor_name`, `creditor_iban` and `creditor_bic` (nullable);
  - `remittance_info` (140, nullable);
  - `end_to_end_id` (35), `message_id` (35) and `uetr` (36);
  - `idempotency_key` (nullable);
  - `reason_code` (nullable);
  - `metadata` (json);
  - `submitted_at`, `settled_at` and `rejected_at`, plus timestamps.

  Unique keys are (`direction`, `message_id`, `end_to_end_id`) and (`user_id`, `idempotency_key`). `SepaPayment->moveTo(SepaPaymentStatus $next, array $attributes = []): bool` is a conditional update (`where status = current`). It returns false when another worker moved it first, and it throws `LogicException` when the move is not allowed.

- [ ] **Step 1: Write the failing tests.**
  - Every allowed move returns true from `canMoveTo`.
  - `settled` to `rejected` and `credited` to `rejected` are refused.
  - `moveTo` on a stale model returns false and leaves the row unchanged.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement it.**
- [ ] **Step 4: Run them.** Expected: PASS.
- [ ] **Step 5: Commit.** `feat(sepa): payments and their states`

### Task 4: Transport interface and the CENTROlink simulator

**Files:**
- Create:
  - `app/Domain/Sepa/Contracts/SepaTransport.php`
  - `app/Domain/Sepa/Transport/SimulatorTransport.php`
  - `app/Domain/Sepa/Transport/CentrolinkTransport.php`
  - `app/Domain/Sepa/Exceptions/TransportException.php`
  - `app/Domain/Sepa/Models/SimulatorMessage.php`
  - migration `create_sepa_simulator_messages_table`, with `id`, `direction` (`to_system`, `from_system`), `message_type`, `xml` (longText), `processed_at` and timestamps
  - `app/Domain/Sepa/Providers/SepaServiceProvider.php`, which binds the transport from `config('sepa.transport')`
  - `app/Domain/Sepa/Console/RunSimulatorCycle.php`, the command `sepa:simulator-cycle`
- Modify: `routes/console.php` to schedule `sepa:simulator-cycle` every minute. It returns at once unless SEPA is enabled with the simulator.
- Test: `tests/Feature/Sepa/SimulatorTransportTest.php`

**Interfaces:**
- Consumes: `Pacs008` and `Pacs002` (`app/Domain/ISO20022/ValueObjects`, `toXml()`), `MessageParser->parseXml()`.
- Produces:
  - `SepaTransport->submit(string $xml, SepaScheme $scheme): void` hands one message to the system. `TransportException` has `notSent(): bool`: true when the message surely did not leave, false when the outcome is unknown.
  - `SimulatorTransport->runCycle(): int` returns how many messages it processed. For each pacs.008 we sent, it answers with a pacs.002 delivered to `SepaInboundHandler::handle()` from Task 6: `ACSC`, or `RJCT` with reason `AC01` when the creditor IBAN fails `Iban::fromString` or its country is not a SEPA country. Use the magic creditor name `REJECT AC04` to force a rejection with `AC04` (account closed) for tests and the demo.
  - `SimulatorTransport->deliverIncoming(string $debtorName, Iban $debtorIban, Iban $creditorIban, string $amount, ?string $remittance): string` builds a pacs.008 from `config('sepa.simulator.counterparty_bic')`, stores it and passes it to the inbound handler in the same cycle. It returns the end-to-end id.
  - `CentrolinkTransport->submit()` always throws `TransportException` with `notSent() === true` and the message "The CENTROlink connection is not configured. A participant must add its own connection here."
  - The constructor of `SimulatorTransport` throws `RuntimeException` in production.

- [ ] **Step 1: Write the failing tests.**
  - `submit()` stores a `to_system` row.
  - `runCycle()` produces one `from_system` pacs.002 with `ACSC` for a valid creditor, `RJCT`/`AC01` for `DE00…`, and `RJCT`/`AC04` for the magic name. Assert by parsing the stored XML.
  - A second `runCycle()` processes nothing.
  - Building `SimulatorTransport` with the environment set to production throws.
  - `CentrolinkTransport->submit()` throws with `notSent()` true.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement it.** Until Task 6 exists, the simulator calls the handler through the container (`app(SepaInboundHandler::class)`). For this task, bind a spy for it in the test.
- [ ] **Step 4: Run them.** Expected: PASS.
- [ ] **Step 5: Commit.** `feat(sepa): transport interface and CENTROlink simulator`

### Task 5: Sending a credit transfer

**Files:**
- Create:
  - `app/Domain/Sepa/Services/SepaPaymentService.php`
  - `app/Domain/Sepa/DataObjects/OutgoingPayment.php` (readonly: `accountUuid`, `creditorName`, `creditorIban`, `creditorBic` nullable, `amount` decimal string, `remittanceInfo` nullable, `idempotencyKey`)
  - `app/Domain/Sepa/Exceptions/SepaPaymentRefused.php` (carries an error code)
- Test: `tests/Feature/Sepa/SendCreditTransferTest.php`

**Interfaces:**
- Consumes:
  - `LedgerPostingService->post(PostingRequest)`, with `PostingLeg(accountUuid, 'EUR', delta, historyType, description)`;
  - `IbanAllocator->forAccount()`;
  - `SepaTransport->submit()`;
  - `Pacs008` constructor (`app/Domain/ISO20022/ValueObjects/Pacs008.php:11`).
- Produces:
  - `SepaPaymentService->send(User $user, OutgoingPayment $p): SepaPayment`.
  - `SepaPaymentService->applyStatus(string $originalMessageId, string $endToEndId, string $status, ?string $reasonCode): void`, used by Task 6 for pacs.002.
  - Ledger references: `sepa:out:{uuid}` (kind `withdrawal`, delta −cents) and `sepa:out:{uuid}:refund` (kind `deposit`, +cents).

- [ ] **Step 1: Write the failing tests.** Seed the balance with `Tests\Support\LedgerBalances::seed()`, use `SimulatorTransport`, and run `runCycle()` where a test needs the answer.
  - **Happy path:** sending 25.00 to a valid German IBAN leaves the payment `submitted`, the balance 25.00 lower and one `to_system` pacs.008. Its debtor IBAN is our account's IBAN, its creditor IBAN is the given one, and its amount is `25.00`. After a cycle the payment is `settled` and the balance is still 25.00 lower.
  - **Simulator rejection:** with the `REJECT AC04` name, after a cycle the payment is `rejected` with `reason_code` `AC04`, and the balance is back.
  - **Repeated rejection:** calling `applyStatus(... 'RJCT', 'AC04')` twice books one refund. Exactly one ledger posting carries the reference `sepa:out:{uuid}:refund`.
  - **Rejection after settlement:** `applyStatus` with `RJCT` on a settled payment changes nothing.
  - **Same idempotency key:** a second send with the same key returns the same payment, with one debit and one message.
  - **Insufficient balance:** `SepaPaymentRefused` with `ERR_SEPA_003`, no payment row and no message.
  - **Transport surely not sent:** bind a transport that throws `notSent() === true`. The payment is `rejected` with reason `NOT_SENT`, and the balance is back.
  - **Transport outcome unknown:** a transport that throws `notSent() === false` leaves the payment `submitted` and the balance debited.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement it.**
  - **Order of operations:** validate the IBAN, the amount and the account owner. Then find or create the payment by (`user_id`, `idempotency_key`), then debit the ledger, then build the pacs.008, then submit, then move the payment to `submitted`.
  - **Message ids:** `message_id` is `FAE` followed by 32 hex characters, `end_to_end_id` is 35 characters or fewer, and `uetr` is a UUID v4. The amount is `bcdiv(cents, '100', 2)`.
  - **Refused amounts:** ≤ 0 or more than two decimals gives `ERR_SEPA_002`. A non-EUR account balance gives `ERR_SEPA_004`.
- [ ] **Step 4: Run them.** Expected: PASS.
- [ ] **Step 5: Commit.** `feat(sepa): send credit transfers`

### Task 6: Receiving messages from the system

**Files:**
- Modify: `app/Domain/Sepa/Services/SepaInboundHandler.php` (from Task 5; add pacs.008)
- Test: `tests/Feature/Sepa/ReceiveCreditTransferTest.php`

**Interfaces:**
- Consumes: `MessageParser->parseXml()`, `IbanAllocator->accountFor()`, `SepaPaymentService->applyStatus()`, `LedgerPostingService`.
- Produces: `SepaInboundHandler->handle(string $xml): void`.
  - For a pacs.002, it calls `applyStatus` for each transaction status. Task 5 already built this part.
  - For a pacs.008 addressed to us, it records an `incoming` payment (`received`), credits the ledger with reference `sepa:in:{message_id}:{end_to_end_id}` (kind `deposit`) and moves the payment to `credited`.
  - It answers through the transport with a pacs.002: `ACSC`, or `RJCT` with `AC01` for an unknown IBAN or `AC06` for a frozen account. A rejected payment books nothing.
  - An unknown message type is logged and ignored.

- [ ] **Step 1: Write the failing tests.**
  - `deliverIncoming(...)` of 40.00 to our account's IBAN, followed by a cycle, credits 40.00, creates a `credited` incoming payment and produces one pacs.002 `ACSC` to the system.
  - Delivering the same XML twice credits once.
  - An unknown `LT` IBAN gives `rejected`/`AC01` and no posting.
  - A frozen account (`frozen = true`) gives `rejected`/`AC06` and no posting.
  - A malformed XML is logged and nothing changes.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement it.** Detect duplicates with the unique key (`direction`, `message_id`, `end_to_end_id`). Catch the unique violation and return.
- [ ] **Step 4: Run them.** Expected: PASS.
- [ ] **Step 5: Commit.** `feat(sepa): receive credit transfers`

### Task 7: Customer API

**Files:**
- Create:
  - `app/Domain/Sepa/Routes/api.php`
  - `app/Http/Controllers/Api/Sepa/SepaPaymentController.php`
  - `app/Http/Controllers/Api/Sepa/SepaAccountController.php`
  - `app/Http/Middleware/SepaEnabled.php`, alias `sepa.enabled`, which answers 404 while off
- Modify: `config/error_codes.php`:
  - `ERR_SEPA_001`: 422, "The IBAN is not valid.";
  - `ERR_SEPA_002`: 422, "The amount must be more than zero, with at most two decimals.";
  - `ERR_SEPA_003`: 422, "There is not enough money in the account.";
  - `ERR_SEPA_004`: 422, "Only euro payments can be sent.";
  - `ERR_SEPA_005`: 404, "This payment was not found.".

  Also add OpenAPI attributes and regenerate `storage/api-docs/api-docs.json` with `APP_URL=http://localhost php artisan l5-swagger:generate`.
- Test: `tests/Feature/Sepa/SepaApiTest.php`

**Interfaces:**
- Consumes: `SepaPaymentService->send()`, `IbanAllocator->forAccount()`.
- Produces:
  - `GET /api/v1/sepa/account?account_uuid=` returns `{iban, bic, account_uuid}`.
  - `POST /api/v1/sepa/payments` (`idempotency.required`, `api.rate_limit:mutation`) takes `account_uuid`, `creditor_name` (max 70), `creditor_iban`, `creditor_bic?`, `amount` and `remittance_info?` (max 140). It returns 201 with the payment.
  - `GET /api/v1/sepa/payments` lists the user's payments, newest first, 20 per page.
  - `GET /api/v1/sepa/payments/{uuid}` returns one payment.
  - The payment JSON has `id`, `direction`, `scheme`, `status`, `amount` (decimal string), `currency`, `creditor_name`, `creditor_iban`, `debtor_name`, `debtor_iban`, `remittance_info`, `reason_code` and `created_at`. It never includes `metadata`.

- [ ] **Step 1: Write the failing tests.**
  - With SEPA off, all routes answer 404.
  - Sending 12.50 answers 201 with `status` `submitted`.
  - Amounts `0`, `-1` and `1.005` answer 422 `ERR_SEPA_002`, and `10.1` is accepted as `10.10`.
  - A bad IBAN answers 422 `ERR_SEPA_001`.
  - Another user's `account_uuid` answers 404 (not 403), with no debit.
  - Another user's payment uuid answers 404 `ERR_SEPA_005`.
  - Without an `Idempotency-Key`, the API answers 400 like other `idempotency.required` routes.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement it.**
- [ ] **Step 4: Run them.** Expected: PASS. Also run `XDEBUG_MODE=off vendor/bin/phpstan analyse --memory-limit=2G app/Domain/Sepa app/Http/Controllers/Api/Sepa tests/Feature/Sepa`, `./vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.php` and `./vendor/bin/phpcs --standard=PSR12 app/Domain/Sepa app/Http/Controllers/Api/Sepa`. Expected: no errors.
- [ ] **Step 5: Commit.** `feat(sepa): customer API for SEPA payments`. Add one CHANGELOG `[Unreleased] Added` entry that says plainly that SEPA payments work against the simulator only, and that the CENTROlink connection is not built.
