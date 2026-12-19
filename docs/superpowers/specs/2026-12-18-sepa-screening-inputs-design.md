# SEPA sanctions screening: what is screened

Owner approval: 2026-12-18 ("Taip, pradėk dabar"), after a legal review of the SEPA sanctions screening. This is the first of five steps. The later steps cover the freeze across all channels, two-person operator decisions, reports to the authority, and more lists.

## Why

The legal review found that the screening checks the wrong data and skips too much:

- Customer screening reads the display name, which the customer can change at any time, and a birth date the customer typed. That birth date can remove a real hit. The Bank of Lithuania anti-money-laundering instructions (Resolution No. 03-98, points 4¹, 25.1 and 25.3) and the European Banking Authority guidelines on restrictive measures (EBA/GL/2024/15, paragraphs 15-17) ask for the verified identity data, and for a new check when that data changes.
- SEPA is open to customers without a completed identity check.
- Every instant payment skips the per-payment check. The SEPA Regulation (EU) No 260/2012, Article 5d(2), forbids that check only when both banks are in the European Union. The European Commission's questions and answers on instant payments (Q160, Q168, Q169) say so.
- Ordinary transfers screen only the other party's name. Resolution No. 03-98, point 26, and EBA/GL/2024/15, paragraphs 20-21, also name the payment purpose and the banks and states in the payment chain.
- The name matcher misses Lithuanian name endings, common transliterations and an initial with a surname ("Putinas", "Lawrow", "V. Putin").

## Goals

1. Customer screening uses the name and birth date from the customer's latest completed identity check. The display name is screened too, without a birth date, because it can be an alias.
2. A birth date that nobody verified never removes a hit.
3. A customer is screened again when their display name changes or an identity check is completed.
4. SEPA (an IBAN, a payment, a payee name check) needs a completed identity check. The demo is exempt.
5. An instant payment skips the per-payment check only when the other bank is in the European Union.
6. An ordinary transfer is also screened on its payment purpose text and on the other bank's country.
7. The matcher finds Lithuanian name endings, common transliterations and an initial with a surname. A fixed test set of true and false matches runs in the build.

## Non-goals

- The freeze across other channels (step 2), second approval and clearance review (step 3), reports (step 4), other lists and owners of business customers (step 5).
- Choosing which country measures apply. The institution's lawyer decides; the list of countries is configuration and empty by default.
- Norway, Iceland and Liechtenstein: the review could not confirm that the instant payment rules apply there yet. Until the institution's lawyer decides, payments with their banks are screened (they are not on the default list).

## Approaches

1. **Screen both names, verified data first (chosen).** The verified name and birth date are the main subject; the display name is a second subject without a birth date. A hit on either is a hit. This follows the review exactly and keeps the alias check.
2. **Screen only the verified name.** Simpler, but an alias that the customer typed would never be screened, and customers without an identity check would not be screened at all.
3. **Refuse to screen customers without an identity check.** Gives "unavailable" for them and so stops their SEPA. Step 4 of the goals already stops them, so this adds nothing.

## Design

### Verified identity

- `App\Domain\Sepa\Screening\VerifiedIdentity` (readonly): `name` (first, middle and last name, at most 140 characters), `birthDate` (Y-m-d or null), `nationality` (or null).
- `VerifiedIdentities::forUser(User): ?VerifiedIdentity` reads the latest completed identity check (`kyc_verifications`, type identity, status completed, from a provider in `sepa.identity_providers`, default `ondato`, by completed_at then id). A row whose names cannot be decrypted is skipped. `VerifiedHolderNames` (payee name check) uses the same reader.

### Customer screening

- Subjects, in this order:
  1. the verified name with the verified birth date (when there is an identity check);
  2. the display name with no birth date, unless it is the same name as the verified one after normalising, or normalises to nothing.
- The first hit counts. The stored row keeps which subject hit (`subject_source`: `identity` or `display`) and its clearance key (`subject_key`), and the case details keep the screened name, the birth date and whether it was verified.
- While a case is open, the row keeps the name that case shows. A "cleared" decision stores the entry for exactly that name, never for the customer's current one. Another name that still hits then opens a case of its own.
- The row keeps a fingerprint of the names and birth dates screened (`subjects_hash`). A stored result whose fingerprint differs from the current one is stale, so a withdrawn identity check or a rename counts at once, also without an event.
- The profile birth date (`user_profiles.date_of_birth`) is no longer read.
- Clearance key: `customerKey(User, string $name, ?string $birthDate)`. Clearing a hit stores the entry for the subject that hit. Clearances made before this change match only where no profile birth date was set; SEPA is off by default, so no live clearance exists.
- A queued job `ScreenSepaCustomer` screens one customer again. It runs when a user's display name changes and when an identity check is completed, for customers who hold a SEPA IBAN, while SEPA is enabled, after the database commit.

### Identity requirement

- `SepaIdentityCheck::passed(User): bool`: true when a verified identity exists and the user's identity approval is valid (`User::hasCompletedKyc()`: approved and not expired), or on the demo (`demo.mode`).
- Without it: the SEPA routes answer 403 (middleware `sepa.identity`), and `SepaPaymentService::send`, `FinventiSwiftPayments::send` and `FinventiDirectDebitCollections::collect` refuse with `ERR_SEPA_015` ("Complete the identity check before you use SEPA."), and the payee name check answers 403 with the same code. The wallet page shows the same sentence.

- Step 1b: a payment names our customer by the verified name, not the display name (`SepaIdentityCheck::holderName`): the payer of a SEPA or SWIFT transfer, the creditor of a direct debit, and the holder registered with Finventi. It is the name our payee check answers with. The demo, with no identity check, keeps the display name. Where an identity check is required, the Finventi registration of an IBAN waits until the holder has one and never sends the display name.

### Instant payments

- `config('sepa.screening.instant_ban_countries')`: the 27 European Union country codes.
- The other bank's countries are the IBAN's country and, when a valid BIC is given, the BIC's country (letters 5 and 6). The payer types the BIC, so it can never lower the check: an instant payment skips the per-payment check only when both countries are in the European Union, and either one in a blocked country holds the payment.
- Outgoing and incoming instant payments skip the per-payment check only for those countries. Otherwise they are checked like ordinary transfers. A hit on an outgoing instant payment refuses it (an instant payment cannot wait); an incoming one is frozen as today.
- An incoming payment also counts the BIC of the bank that sent it (`instructing_agent_bic`; for SWIFT and T2 the payer bank's BIC and address country from Finventi).
- Ruling: a refused outgoing instant payment answers with the generic `ERR_SEPA_010` and opens an operator case (`instant_screening_refused`) with the details, so the customer is not told which list or name hit.

### Ordinary transfers

- The payment purpose text is screened against the strong listed names only (`SanctionsNameMatcher::inText`). Words count only when they stand next to each other, each alike (the matcher's `alike`). The whole listed name in its order hits. For a person, the first and last listed word in either order also hit (the middle name left out), and so do the first name's initial and a surname of five letters or more, in either order. For a company, its words without the legal form hit; a single word left hits only when it has at least seven letters, is not a common word, and appears in the text as a word. Russian legal forms written out in Latin letters count as legal forms. A hit records `via: remittance`.
- `config('sepa.screening.blocked_countries')` (env `SEPA_SCREENING_BLOCKED_COUNTRIES`, empty by default): a payment whose other bank is in one of these countries is held like a hit, with the list "Country measure". `ScreeningGate` checks it before any list, so it covers every rail: SEPA, SWIFT (the IBAN, the BIC and the creditor country), incoming SWIFT and T2, and direct debits. It needs no list, so it counts even while our customer cannot be screened. It has no entity key, so no clearance is stored and every such payment waits for an operator.
- An operator's release stores a payee clearance only for a hit on the payee's name. A hit in the purpose text or a country measure is decided payment by payment, and the purpose text check ignores the payee's clearances. Every case shows where the hit came from (`via`: name, remittance or country).

### Matcher

- Words are also alike when one is the other plus a Lithuanian ending (`AS`, `IS`, `YS`, `IUS`, `US`, `IENE`, `AITE`, `YTE`, `UTE`, `ONE`), with a stem of at least four letters.
- Words are also alike when their transliteration keys are equal. The key maps `SCH`, `SH`, `SZ` to `S`, `CH`, `KH` to `H`, `ZH` to `Z`, `W` to `V`, `PH` to `F`, `Y` and `J` to `I`, `KS` and `X` to `KS`, `CK` and `Q` to `K`, and collapses doubled letters. Both words need at least five letters.
- An initial and a surname: a person's listed name of two or more words hits a subject of exactly two words when one word is a single letter equal to the first letter of the listed first word, and the other word is alike to the listed last word, which has at least five letters. Either order counts ("V. Putin", "Putin V.").
- The list index also keeps each listed word's transliteration key, so a candidate is found through the key as well as through the raw word. Only words within two letters of the subject word's length are compared, and words without letters (dates, invoice numbers) only when equal. On a made-up list of 25,000 names the search takes about 40 ms for a two-word name and about 140 ms for a sixteen-word purpose text. The cached index grows from about 6 MB to about 11 MB; reading it takes about 50 ms per screening, and building it after an import or a deploy about 120 ms plus the database read. That stays well inside the 2,000 ms budget, so no warm-up is added (ruling; if it is wrong, the first instant payment after an import is refused with "try again").
- Not covered yet: case endings other than the nominative ("Petrenkai", "Ivaną"), and matching the other bank's BIC against listed banks.
- Deferred: each refused outgoing instant payment opens its own operator case, so repeated attempts give repeated cases.
- `tests/Unit/Domain/Sepa/SanctionsMatchReferenceSetTest.php` holds the reference set: the known misses must hit, and a list of ordinary Lithuanian and European names must not.

## Testing

- Customer screening: hit through the verified name, hit through the display name, a different verified birth date excludes, a typed profile birth date never excludes, a cleared hit stays cleared for the same subject, a changed display name and a completed identity check each screen again.
- Identity requirement: no IBAN, no payment and no payee check without an identity check; the demo still works.
- Instant payments: a Swiss and a British IBAN are screened, a German one is not, a BIC country overrides the IBAN country.
- Ordinary transfers: a listed name in the purpose text holds the payment; an ordinary word does not; a blocked country holds the payment.
- Matcher: the reference set (52 cases: 17 known misses now hit, about 35 ordinary names do not).
- Payer name: the verified name on a SEPA payment and on the Finventi account registration; the display name in the demo.
