# SEPA sanctions: the Annex XIX transaction ban and the rule for Russian customers

Step 5e of the sanctions work. It follows the lists of steps 5a and 5c and the business customers of step 5d.

## Why

The legal review of 2026-12-18 (point S3) found two Russia measures that a list of names does not cover.

1. Council Regulation (EU) No 833/2014, Article 5aa, bans any transaction with the entities in its Annex XIX. The ban also covers their majority-owned subsidiaries and anyone acting for them. It is a transaction ban, not an asset freeze.
2. Article 5b bans payment services and electronic money for Russian nationals, people who live in Russia, and companies established there. Citizens of the European Union, the European Economic Area and Switzerland are exempt. People with a residence permit in one of those countries are exempt as well. The same exemptions apply to the limit of 100,000 euro on deposits.

The owner decided on 2026-12-20 that a Russian national or resident gets no SEPA account unless an exemption applies. The customer states the country where they live when they ask for SEPA.

## Goals

- An operator enters an Annex XIX entity by hand, like the designations of step 5a, under the source "Annex XIX of Council Regulation (EU) No 833/2014". Only companies and other organisations can be entered there.
- Payments and customers are screened against these entries like any other designation. A hit is called a transaction ban in cases and reports.
- A transaction ban refuses money. It never freezes it. An incoming payment from a banned entity is refused with reason RR04. On the Finventi path the payment is sent back with RR04. An outgoing payment to a banned entity is held for the operator, as every outgoing hit already is. The operator then sends it or refuses it.
- An asset freeze list always wins over a ban. A name that is on both kinds of list is frozen, because sending the money back would make it available to a listed person.
- A ban counts only after the freeze lists answered clear. While they cannot answer, the payment waits or is refused as in any outage (final review, 2026-12-20).
- A customer check goes on past a ban hit, so a listed owner or manager of a banned company still leads to a freeze. Where a customer has both, the freeze is the row that blocks them.
- A business is checked only with its country of registration, because the Russia rule reads it.
- SEPA opens only after the customer has stated the country where they live.
- SEPA stays closed to a covered customer unless a compliance officer has recorded an exemption. A customer is covered when the identity check shows a Russian nationality or a Russian identity document, when they live in Russia, or when they act for a business registered in Russia.

## Non-goals

- Subsidiaries and agents of Annex XIX entities that are not entered by hand. Only ownership data can find them. The commercial list of step 5f (OpenSanctions) can add part of it later.
- Country measures on payment chains, for example payments through banks in occupied regions. The legal review leaves them to the institution's lawyer.
- Ending the relationship with a covered customer who already has a SEPA account. SEPA closes for them, and the money stays on the account. The lawyer decides how it is paid out.
- Checking the deposit limit of 100,000 euro. A covered customer without an exemption gets no account. A customer with an exemption is outside the limit as well.

## Approaches

### The Annex XIX entities

1. **Entries by hand under a new source (chosen).** The annex has a few dozen entities and changes rarely. Step 5a already gives an operator page, the immediate customer check, the audit rows and the retirement by a compliance officer.
2. **An import of the annex from EUR-Lex.** The annex is published only inside the consolidated text of the regulation. Reading it from the HTML breaks whenever the layout changes.
3. **Waiting for the commercial list.** Step 5f imports OpenSanctions. It is not bought yet, so the ban would stay unchecked until then.

### Russian customers

1. **A check in the SEPA identity gate (chosen).** Every SEPA route and page already passes through `SepaIdentityCheck::refusal()`. Adding the rule there closes SEPA in one place, with its own error code.
2. **A check on each payment.** It would allow an account to be opened and then refuse every payment. The rule bans the account itself.
3. **The identity provider's data only.** Ondato reports the nationality and the country of the document, but not where the person lives. That leaves people who live in Russia without a Russian passport unchecked.

## Decisions

1. The customer states their country of residence once. Only a compliance officer can change it later. A customer could otherwise change Russia to another country to open SEPA.
2. A customer is covered when the identity check shows the nationality RU or RUS, or a document issued by RU or RUS. A Russian passport is enough, even when the nationality field is empty.
3. An exemption is recorded by a compliance officer after seeing the document. It names its kind, which is citizenship or a residence permit, the country, which must be in the European Union, the European Economic Area or Switzerland, and an optional end date. A residence permit stops counting on the day after its end date, and SEPA closes again.
4. A business registered in RU or RUS closes SEPA for its owner and its members. An exemption does not apply to a business, because the regulation exempts only natural persons.
5. A customer who is already covered keeps their accounts and balances. The SEPA routes refuse them with the new code, and the operator ends the relationship with the lawyer.
6. A refused incoming payment from a banned entity opens a screening case with the hit. The case gives the operator and the report task the facts. The reporting duty is decided by the compliance officer on the report task of step 4a.
7. When the operator confirms a customer's hit on a ban entry, the customer is blocked and their accounts are frozen, as for any confirmed hit. No transaction with them may run. The case note says that the ban, not an asset freeze, is the reason.
8. The customer texts name the European Union rule plainly. They are not about an open sanctions check, so the neutral texts of step 3c do not apply.
9. The residence declaration is a customer due diligence record. It is kept after the account is deleted, like the other SEPA compliance records, and it is exported to the customer, because it holds nothing they did not tell us.

## What the customer sees

- `ERR_SEPA_017` (403): "Tell us the country where you live before you use SEPA payments." The web page shows a form for the two-letter country code. The API takes it at `POST /api/v1/sepa/residence`.
- `ERR_SEPA_018` (403): "SEPA payments are not available on this account. European Union rules do not allow them for citizens and residents of Russia, or for companies registered there. The rules do not apply to citizens of the European Union, the European Economic Area or Switzerland, or to people with a residence permit there. If one of these applies to you, contact support with the document."
- `ERR_SEPA_019` (422): "The country where you live is already recorded. Contact support to change it." It is returned when a customer states a different country the second time. The same country again succeeds.

## Data

`sepa_residence_declarations` has one row per customer. It holds the user id without a foreign key, the residence country, when it was declared, and the exemption with its kind, country, end date, the compliance officer and a note. Each change writes an audit row: `sepa.residence_declared`, `sepa.residence_changed`, `sepa.russia_exemption_recorded` and `sepa.russia_exemption_removed`.

## Operator page

The admin page "SEPA residence" lists the declarations. A compliance officer can change the country, record an exemption and remove it, each with a note.
