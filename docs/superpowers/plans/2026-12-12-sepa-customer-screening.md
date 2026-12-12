# SEPA Customer Screening Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Screen our own SEPA customers daily and after every list change, stop per-payment list checks of instant payments, add an allow-list, hold ordinary outgoing hits, and catch distinctive company names inside longer names.

**Architecture:** Extend the existing `App\Domain\Sepa\Screening` pieces. Birth dates are read by the importer. Allow-list keys are passed into providers through `ScreeningSubject`. A new `CustomerScreening` service stores one row per user. The payment service and the inbound handler read that row.

**Tech Stack:** PHP 8.4, Laravel 12, Pest, MySQL/MariaDB, SQLite in tests.

**Spec:** docs/superpowers/specs/2026-12-12-sepa-customer-screening-design.md

## Global Constraints

- Money changes go only through `LedgerPostingService`, with stable references: `sepa:out:{uuid}`, and `sepa:out:{uuid}:refund` via `ensureRefund`.
- Every operator command needs an admin `--operator-email` and a `--note`, and writes an audit row (`SepaExceptionQueue::audit`).
- Tests that touch Cache set `config(['cache.default' => 'array'])`.
- All visible text is plain, full sentences.
- Never `(float)` for money.

## Review Focus

- A customer with no screening row yet (an IBAN made before the deploy) must not be let through unchecked. `status()` screens them now.
- A list that is unavailable or stale must stop customer payments. It must never mark a customer clear.
- A cleared entry must not hide a different list entry, or the same person after a name or birth-date change.
- A held payment must never be submitted twice, and a refused one must be refunded exactly once.
- An instant incoming payment to a blocked customer is frozen, even though its other party is not checked.

---

### Task 1: Birth dates on the list and in matching

**Files:**
- Migration: `database/migrations/2026_12_12_100000_add_birth_dates_to_sepa_sanctions_names.php`
- Create: `app/Domain/Sepa/Screening/SanctionsBirthDates.php`
- Modify: `EuSanctionsListImporter::names()`, `ScreeningSubject` (add `?string $birthDate = null`, `array $clearedKeys = []`), `EuSanctionsScreening` (cache key `sepa:sanctions:eu:v2:...`, row index 4 = birth dates)
- Tests: `tests/Unit/Domain/Sepa/SanctionsBirthDatesTest.php`, plus additions to `tests/Feature/Sepa/SanctionsListImportTest.php` and `EuSanctionsScreeningTest.php`

**Interfaces:**
- Produces:
  - `SanctionsBirthDates::fromElements(iterable<DOMElement>): ?string`;
  - `SanctionsBirthDates::excludes(?string $tokens, ?string $birthDate): bool`;
  - `ScreeningSubject::$birthDate`;
  - `ScreeningSubject::$clearedKeys`.

**Tests:**
- `excludes`:
  - a full date excludes a different date and keeps the same one;
  - a year-only token keeps any date in that year;
  - circa keeps plus or minus one year;
  - a range keeps a year inside it;
  - null on either side never excludes.
- Import stores `1937-04-28` and `1966` for the fixture entity.
- Screening: a person with a matching name and a different birth date is clear, and the same person with no birth date hits.

### Task 2: Allow-list keys in the providers

**Files:**
- Migration: `2026_12_12_100100_create_sepa_screening_clearances_table.php`
- Create: model `SepaScreeningClearance`, service `ScreeningClearances` (`keysFor(string $kind, string $subjectKey): list<string>`, `add(...)`, `subjectKey` helpers `forCustomer(User, ?string $birthDate)` and `forCounterparty(string $iban, string $name)`)
- Modify: `ScreeningResult::hit($list, $matched, ?string $entityKey = null)`, plus `EuSanctionsScreening` and `SimulatedSepaScreening`, which skip cleared keys

**Tests:**
- A cleared entity key lets the subject pass when it is the only match.
- A second listed entity still hits.
- A revoked entry does not apply.
- The simulated provider honours its keys.

### Task 3: Customer screening

**Files:**
- Migration: `2026_12_12_100200_create_sepa_customer_screenings_table.php`
- Create:
  - model `SepaCustomerScreening`;
  - service `CustomerScreening` (`screen(User): SepaCustomerScreening`, `status(User): string` with constants CLEAR/BLOCKED/UNAVAILABLE, `listRef(): ?string`);
  - commands `sepa:screen-customers` and `sepa:customer-hit`.
- Modify:
  - `ImportSanctionsList` (after `imported`, run the customer screening);
  - `routes/console.php` (daily `sepa:screen-customers`);
  - `SepaServiceProvider` (register the commands).

**Tests:**
- Screening and status:
  - a clear customer gets a stored row;
  - a hit opens one case and blocks the customer;
  - a repeated screen opens no second case;
  - an unavailable list gives `unavailable` and never `clear`;
  - a stale row is screened again on `status()`.
- Operator decisions:
  - `confirmed` keeps the customer blocked after a clean rescreen;
  - `cleared` unblocks and adds a clearance;
  - a name change makes the old clearance stop applying.
- Commands:
  - `sepa:screen-customers` screens only users with a SEPA IBAN;
  - a non-admin operator is refused.

### Task 4: Payments, instant without checks, and the outgoing hold

**Files:**
- Modify:
  - `SepaPaymentStatus` (`Held`, with transitions);
  - `SepaPaymentService` (customer status first; skip the other-party check for instant; hold on hit);
  - `SepaInboundHandler` (customer blocked: freeze; skip the other-party check for instant);
  - `SepaOperatorActions` (held outgoing: `sent` and `rejected`);
  - `DecidePayment` help text;
  - wallet status labels;
  - the Filament colour;
  - OpenAPI annotations and `api-docs.json`;
  - the demo texts on the send and other-bank pages.

**Tests:**
- Outgoing:
  - a blocked customer gets ERR_SEPA_012 on both schemes;
  - an instant payment to a listed name is submitted;
  - an ordinary payment to a listed name is held, debited and has a case.
- Operator decisions on a held payment:
  - `sent` submits once and adds a clearance, and the next payment to the same IBAN and name is not held;
  - `rejected` refunds once.
- Incoming:
  - an instant payment from a listed name is credited;
  - an instant payment to a blocked customer is frozen;
  - an ordinary payment from a listed name is still frozen.

### Task 5: Company names inside a longer name

**Files:**
- Modify: `SanctionsNameMatcher` (company rule, with the legal-form words and the common-words list).
- Measure on the real list. Record the numbers in the spec.

**Tests:**
- "Sberbank of Russia" hits the listed company "Sberbank".
- "Rosneft Trading SA" hits "Rosneft".
- "Progress Energy LLC" does not hit a listed one-word "Progress".
- A person's one-word name never hits inside a longer name.

### Finish

- CLAUDE.md SEPA bullets, the CHANGELOG, the three env examples (comment only), and the FAQ line.
- Final fresh review on the most capable model. Then the PR.
