# SEPA Plan 4: Demo Wallet Pages and Public Pages Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A visitor on the FinAegis demo site can see their IBAN, receive a payment from a simulated other bank, send an ordinary or instant SEPA payment with a payee name check, and follow each payment until it settles. After that works on the demo, the public pages say what is built, honestly.

**Architecture:** Web pages under `/wallet/sepa` (session auth, behind the existing `sepa.enabled` middleware) call the services that plans 1 to 3 built: `IbanAllocator`, `PayeeCheckGate`, `SepaPaymentService::send` and `SimulatorTransport::deliverIncoming`. No new money path: every booking still goes through the SEPA services and `LedgerPostingService`. The old bank deposit and withdrawal pages point to the new pages while SEPA is on. The public pages change in a second pull request, after the demo is switched on and checked.

**Tech Stack:** Laravel 12 Blade (x-app-layout), Pest feature tests, the plan 1 to 3 SEPA domain.

**Spec:** docs/superpowers/specs/2026-12-10-sepa-centrolink-connector-design.md

## Global Constraints

- Everything stays off by default (`SEPA_ENABLED=false`); every new route sits behind `sepa.enabled` (404 while off).
- The "other bank" page works only with `sepa.transport` = `simulator` and never in production (the simulator class already throws there; the page must answer 404 before that).
- Money: euro only, decimal strings with at most two decimals, bcmath, never floats.
- No balance write outside the SEPA services and `LedgerPostingService`.
- Texts follow the CLAUDE.md writing rules: plain full sentences, no abbreviations in visible text except IBAN, BIC and SEPA (the scheme's own names), no slogans.
- Anti-goals from the spec: no page says the connector is certified, tested with the Bank of Lithuania or ready for production; no page names a feature that exists only as messages; an instant payment is never shown as failed while it is `unknown`.
- The public page update ships only after the demo works (owner: no early announcement).
- Owner decisions from plan 3 stand: a payee name that does not match needs the customer's confirmation.

## Review Focus

1. A visitor types another person's IBAN into the other-bank page: the page must only ever pay the visitor's own IBAN.
2. A visitor floods the other-bank page: per-user limits (5 a minute, 20 a day, at most 1,000.00 EUR each) must hold, counted with `Cache::add` + `increment`.
3. A double submit of the send form: the hidden idempotency key must make it one payment.
4. Another user's payment uuid in the detail URL: 404, never the payment.
5. An `unknown` instant payment on the detail page: shown as "waiting for the answer", never as failed.

---

### Task 1: SEPA overview page

**Files:**
- Create: `app/Http/Controllers/Wallet/SepaWalletController.php`
- Create: `resources/views/wallet/sepa/index.blade.php`
- Modify: `routes/web.php` (inside the `wallet.` group: `Route::prefix('sepa')->name('sepa.')->middleware('sepa.enabled')->group(...)`)
- Test: `tests/Feature/Sepa/WalletPagesTest.php`

**Interfaces:**
- Produces: route names `wallet.sepa.index`, controller `SepaWalletController` with `index(Request): View`, private `account(User): Account` (the user's first account, 404 when none).

- [ ] Step 1: tests: `index answers 404 while SEPA is off`; `index shows the account IBAN, the BIC and the euro balance` (IBAN from `IbanAllocator::forAccount`, balance "0.00" when the account holds no euro, with the sentence that the first payment must come in from another bank); `index lists the user's last 20 payments and not another user's`.
- [ ] Step 2: run, expect FAIL (route missing).
- [ ] Step 3: implement. Status labels come from one private map in the controller, shared by all pages: pending "Waiting to be sent", submitted "Sent, waiting for the answer", unknown "Waiting for the answer", received "Received, being checked", settled "Done", credited "Done", rejected "Rejected", returned "Returned" (use the real `SepaPaymentStatus` cases; any case missing from the map shows its value).
- [ ] Step 4: run, expect PASS. Commit `feat(sepa): wallet overview page with the account IBAN`.

### Task 2: Send page with the payee name check

**Files:**
- Modify: `SepaWalletController` (`create`, `checkPayee`, `store`), `routes/web.php`
- Create: `resources/views/wallet/sepa/send.blade.php`
- Test: `tests/Feature/Sepa/WalletPagesTest.php`

**Interfaces:**
- Consumes: `PayeeCheckGate::check(Iban, string): PayeeCheck`, `SepaPaymentService::send(User, OutgoingPayment): SepaPayment`, `SepaPaymentRefused` (error code + context).
- Produces: routes `wallet.sepa.create` (GET), `wallet.sepa.check` (POST), `wallet.sepa.store` (POST).

- [ ] Step 1: tests: `the form carries a fresh idempotency key`; `checkPayee shows match, close match with the suggested name, no match, or not possible`; `store without a match and without confirmation returns to the form with ERR_SEPA_009's text`; `store with confirmation sends and redirects to the payment page`; `the same idempotency key twice makes one payment`; `a refused payment shows the error code's description` (ERR_SEPA_001, 003, 004 as a dataset); `instant scheme is sent as sct_inst`.
- [ ] Step 2: run, expect FAIL.
- [ ] Step 3: implement. Validation like the API: name 1-70, IBAN, optional BIC (8 or 11 letters and digits), amount `regex:/^\d+(\.\d{1,2})?$/`, reference up to 140, scheme `sct|sct_inst`, `payee_check_accepted` boolean, `idempotency_key` uuid. Errors from `config('error_codes.<code>.description')`. `checkPayee` flashes the result and old input back to the form; confirmation checkbox shown only when the result is not a match.
- [ ] Step 4: run, expect PASS. Commit `feat(sepa): send page with the payee name check`.

### Task 3: Payment page

**Files:**
- Modify: `SepaWalletController` (`show`), `routes/web.php`
- Create: `resources/views/wallet/sepa/show.blade.php`
- Test: `tests/Feature/Sepa/WalletPagesTest.php`

**Interfaces:**
- Consumes: `SepaPaymentPresenter::toArray`, `sepa_events` rows of the payment (same read as the admin `history()`).
- Produces: route `wallet.sepa.show` (`/wallet/sepa/payments/{uuid}`, `whereUuid`).

- [ ] Step 1: tests: `show answers 404 for another user's payment`; `show lists the history in order`; `an unknown instant payment says it is waiting for the answer and never says failed`; `the page refreshes itself every 5 seconds only while the payment is not final` (meta refresh present for pending, submitted, unknown; absent for settled).
- [ ] Step 2: run, expect FAIL.
- [ ] Step 3: implement.
- [ ] Step 4: run, expect PASS. Commit `feat(sepa): payment page with its history`.

### Task 4: The other bank (demo only)

**Files:**
- Modify: `SepaWalletController` (`otherBank`, `payIn`), `routes/web.php`, `config/sepa.php` (`simulator.counterparty_iban`, default `DE89370400440532013000`; `simulator.pay_in_max_amount` default `1000.00`)
- Create: `resources/views/wallet/sepa/other-bank.blade.php`
- Test: `tests/Feature/Sepa/WalletPagesTest.php`

**Interfaces:**
- Consumes: `SimulatorTransport::deliverIncoming(string $debtorName, Iban $debtorIban, Iban $creditorIban, string $amount, ?string $remittance, SepaScheme $scheme): string`.
- Produces: routes `wallet.sepa.other-bank` (GET), `wallet.sepa.pay-in` (POST).

- [ ] Step 1: tests: `other bank answers 404 unless the transport is the simulator`; `pay-in always pays the visitor's own IBAN, ignoring any IBAN in the request`; `an instant pay-in is credited at once` (balance and a credited payment); `an ordinary pay-in arrives after a simulator cycle`; `a sender name on the simulated sanctions list is rejected and the page says so`; `more than 1000.00 is refused`; `the sixth pay-in in a minute and the 21st in a day are refused` (array cache store).
- [ ] Step 2: run, expect FAIL.
- [ ] Step 3: implement. Resolve the transport with `app(SimulatorTransport::class)` only after the transport check. Counters: `Cache::add($key, 0, $ttl)` then `Cache::increment($key)`, keys `sepa:payin:m:{user_id}` (60 s) and `sepa:payin:d:{user_id}:{Y-m-d}` (1 day). The page says plainly that this simulated bank moves no real money.
- [ ] Step 4: run, expect PASS. Commit `feat(sepa): demo page where a simulated bank pays the visitor`.

### Task 5: Old bank pages point to SEPA, documents

**Files:**
- Modify: `resources/views/wallet/deposit-bank.blade.php`, `resources/views/wallet/withdraw-bank.blade.php`, `app/Http/Controllers/WithdrawalController.php` (`store`)
- Modify: `.env.example` (comment for the demo setup), `CHANGELOG.md` [Unreleased], CLAUDE.md SEPA section (the wallet pages)
- Test: `tests/Feature/Sepa/WalletPagesTest.php`

- [ ] Step 1: tests: `the bank deposit page shows the IBAN card while SEPA is on, and not while off`; `the bank withdrawal page links to the SEPA send page while SEPA is on`; `the old withdrawal refuses EUR while SEPA is on and points to the SEPA page, and still takes USD`.
- [ ] Step 2: run, expect FAIL.
- [ ] Step 3: implement.
- [ ] Step 4: run the whole `tests/Feature/Sepa` folder, PHPStan on the changed files, PHPCS. Commit.

**PR A ends here** (post-phase-review, final review, merge). Then: release, deploy to the demo, switch SEPA on in the demo `.env` (owner's temporary sudo), check every page by hand on the demo.

### Task 6: Public pages (PR B, only after the demo check)

**Files:**
- Modify: `resources/views/features/payment-rails.blade.php` (SEPA section), `resources/views/features/iso20022.blade.php` (SEPA messaging card), `resources/views/features/index.blade.php` (payment rails line)
- Test: `tests/Feature/Sepa/PublicPagesTest.php`

- [ ] Step 1: tests assert the pages contain the status words for each part ("Tested against the simulator" for credit transfers, instant payments, returns, recalls, reconciliation, name check and screening; "Message only" for direct debits) and never contain "certified", "production-ready" or "tested with the Bank of Lithuania".
- [ ] Step 2: run, expect FAIL.
- [ ] Step 3: rewrite the sections: a status table, the four things a company needs besides FinAegis (licence, participant agreement with the Bank of Lithuania, scheme adherence, the technical connection and its tests), screening as the company's own duty, and a link to the demo.
- [ ] Step 4: run, expect PASS; CriticalRoutes and SchemaMarkup tests stay green. Commit, PR, merge, release, deploy.
