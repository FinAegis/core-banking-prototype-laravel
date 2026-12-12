# SEPA customer screening, instant payments without per-payment checks, and an allow-list

Owner approval: 2026-12-12 ("ok go"), after the compliance check of the EU sanctions list adapter (v7.20.4).

## Why

Article 5d of the SEPA Regulation (EU) No 260/2012, as amended by the Instant Payments Regulation (EU) 2024/886, has applied since 9 January 2025 to every payment service provider that offers instant credit transfers:

- Paragraph 1: the provider checks whether any of its own customers is subject to EU targeted financial restrictive measures. It does so right after every new or amended measure takes effect, and at least once every calendar day.
- Paragraph 2: while an instant credit transfer is being executed, neither the payer's nor the payee's provider may check the payer or the payee against those measures in addition to the paragraph 1 checks.

FinAegis v7.20.4 does the opposite. It checks the other party of every SEPA payment, instant ones included, and it never checks its own customers. Ordinary (non-instant) SEPA credit transfers may still be checked one by one.

The owner also answered the false-hit questions:
1. A false hit needs a way past it ("ok"). The European Banking Authority guidelines on restrictive measures (November 2024) allow cleared names, if each decision is documented and reviewed when the list or the customer's details change.
2. Exact acronyms such as "ESO" keep hitting ("ok").
3. Company names inside a longer name: build the recommended rule.

## Goals

1. Screen our own SEPA customers against the active list, after every changed list and at least daily. Use the customer's date of birth when both sides have one.
2. Stop the per-payment list check for instant payments in both directions. Ordinary SEPA transfers keep it.
3. Add an allow-list of cleared matches that an operator fills with a reason. An entry applies only to the same subject details and the same list entry.
4. Hold an ordinary outgoing payment that hits, instead of refusing it, until an operator sends or refuses it.
5. Let a company's distinctive one-word name hit inside a longer payee name, after legal-form words are removed.

## Non-goals

- Reporting to the national authority. The operator does that outside the system and writes it in the decision note.
- Ownership and control (the 50% rule). A list of names cannot show it.
- Other lists (the United Nations list, national lists, the US Treasury list).
- Changing the simulated demo provider's list.

## Design

### Birth dates on the list

- `sepa_sanctions_names.birth_dates` (text, nullable) holds the entity's birth dates as comma-separated tokens:
  - `YYYY-MM-DD`;
  - `YYYY-MM`;
  - `YYYY`;
  - `YYYY..YYYY` for a range.
  A `~` prefix marks a date given as "circa".
- `SanctionsBirthDates::excludes(?string $tokens, ?string $birthDate): bool` is true only when both sides are known and no token fits:
  - a full date must be equal;
  - a month must have the same year and month;
  - a year must be the same year;
  - a range must contain the year;
  - circa widens a year to plus or minus one year.
- The screening subject carries an optional birth date (`Y-m-d`). A listed person whose birth dates exclude it is not a hit. Companies never carry birth dates.

### Allow-list

- Table `sepa_screening_clearances` has these columns:
  - `id`;
  - `kind` (`customer` or `counterparty`);
  - `subject_key` (sha256);
  - `entity_key`;
  - `matched_name`;
  - `subject_name`;
  - `reason`;
  - `cleared_by`;
  - `revoked_at`;
  - timestamps.
- The subject key covers the details that were cleared:
  - for a customer: user id, normalised name and birth date;
  - for a counterparty: IBAN and normalised name.
  When the customer's name or birth date changes, the key changes, and the entry no longer applies.
- `ScreeningResult::hit()` gains an `entityKey`:
  - `eu:{logicalId}` for the EU list;
  - `simulated:{normalised entry}` for the simulated list.
- `ScreeningSubject` gains `clearedKeys`. Providers skip a match whose entity key is cleared and go on to the next candidate. A new list entry, or a different entity, still hits.

### Customer screening

- Table `sepa_customer_screenings` has these columns:
  - `user_id` (unique);
  - `list_ref` (`eu:{globalFileId}`, or `simulated`);
  - `status` (`clear`, `hit` or `unavailable`);
  - `entity_key`;
  - `matched_name`;
  - `confirmed_at`;
  - `checked_at`;
  - timestamps.
- `CustomerScreening` has two methods:
  - `screen(User)` checks the user's name and `user_profiles.date_of_birth` through ScreeningGate. On a new hit it opens a `customer_screening_hit` case with the user, list and matched name.
  - `status(User)` returns `clear`, `blocked` or `unavailable`. It screens the customer again when the stored row is older than `sepa.screening.eu.max_age_hours` or belongs to another list. This is the paragraph 1 check of that customer, done at most once per list and day, so it is not a per-payment check.
- A customer is blocked while the row has status `hit`, or `confirmed_at` is set. A confirmed customer stays blocked after a new clear result, until an operator clears them.
- The command `sepa:screen-customers` screens every user who owns an account with a SEPA IBAN. It runs daily, and after every import that changed the list.
- The command `sepa:customer-hit {user} cleared|confirmed --note= --operator-email=` is for an admin only and writes an audit row.
  - `cleared` adds a customer allow-list entry, screens the customer again and resolves the case.
  - `confirmed` sets `confirmed_at` and keeps the case open for the report.
- Effect on payments:
  - outgoing (any scheme): blocked gives `ERR_SEPA_012`, and unavailable gives `ERR_SEPA_011`;
  - incoming (any scheme): blocked freezes the payment, with the hit recorded as `kind: customer`, and unavailable rejects it with MS03.

### Instant payments

- `SepaPaymentService` and `SepaInboundHandler` skip the other-party check when the scheme is SEPA Instant. Ordinary transfers keep it.

### Outgoing hold

- A new status `held` is added:
  - `pending` → `held` → `submitted` or `rejected`.
- An ordinary outgoing payment whose other party hits is recorded and debited, then moved to `held`. A `screening_hit` case is opened with the payment, and the API answers with the payment (status `held`), not `ERR_SEPA_010`.
- `sepa:decide <uuid> sent|rejected` handles a held payment:
  - `sent` adds a counterparty allow-list entry and submits the message (not sent: rejected and refunded).
  - `rejected` rejects the payment with reason `LEGL` and refunds it.
  - Both resolve the case.

### Company names

- The matcher removes legal-form words for companies only. Examples:
  - PJSC, OJSC, JSC, LLC, LTD, LIMITED, GMBH, AG, AO, OOO, ZAO, PAO, OAO, INC, CORP, CO, SA, SL, BV, NV, PLC, SRL;
  - PUBLIC, JOINT, STOCK, COMPANY, CLOSED, OPEN, LIABILITY, SOCIETY;
  - OF, THE.
- A company whose remaining name is one word of 6 or more letters, and not on a common-words list, hits when that word appears in the payee's name.
- Measured on the real list of 2026-12-11 (1,850 companies; 500 have a one-word name of 6 or more letters):
  - With a 7-letter minimum and the common-words list, 319 one-word names qualify.
  - Of 143 test payee names, it gives no false hits on 137 ordinary European and Lithuanian companies. That includes Maxima, Aurora, Horizon, Sistema, Wagner and Avangard.
  - It catches six real listed companies inside longer names, for example Sberbank, Rosbank, AvtoVAZ, Promsvyazbank and Belaruskali.
  - With a 6-letter minimum, 19 ordinary companies would hit, among them Maxima LT, Signal Iduna and Aurora Travel. So the minimum is 7 letters, and "Alrosa" (6 letters) still hits only as an exact name.
  - The common-words list is in `SanctionsNameMatcher::COMMON_COMPANY_WORDS`. It should be checked again when the list grows, and an operator can clear any other false hit.

## Approaches considered

- **Per-payment check of instant payments using stored customer results, without a daily job.** It is rejected because paragraph 1 requires the daily and after-change check anyway.
- **Refusing outgoing hits and relying on the allow-list only.** It is rejected because the customer would have to retry, and the owner was told outgoing hits would wait for an operator.

## Left to the builder

The column sizes, the case texts, and the error text for `ERR_SEPA_012`.
