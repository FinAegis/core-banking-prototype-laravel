# SEPA sanctions: clearances are reviewed when the list entry changes and every year

This is step 3b of the sanctions work. It follows the legal review of 2026-12-18, point M7. The review itself stays outside the repository.

## Why

A clearance says that a customer or another party is not the person behind one list entry. Today a clearance never ends. When the European Union amends that entry, for example by adding an alias or a birth date, the clearance still lets the match pass. The supervisor expects the allow-list to be reviewed right after a new or changed measure, and the review asks for a review at least once a year as well.

## Goals

- Each clearance stores a fingerprint of its list entry. The fingerprint covers:
  - the entry's type and reference;
  - its names and aliases;
  - its birth dates;
  - the date of its last amendment.
- When the fingerprint changes, the clearance is suspended and a case is opened. A suspended clearance no longer lets the match pass. A customer is screened again at once, and another party is held at their next payment.
- Every clearance is due for review twelve months after it was made or last renewed. A case is opened thirty days before. When the date passes, the clearance is suspended in the same way.
- An operator renews a clearance after reviewing it. Renewing creates a clearance in effect, so it needs the second approval from step 3a.

## Non-goals

- The neutral customer texts and the time limits for held payments are step 3c.
- A list entry that leaves the list needs no review, because nothing can hit it any more. Its clearance is left as it is.

## Approaches

1. **A fingerprint on each clearance, checked after every list import and once a day (chosen).** It is cheap, because there are few clearances. It follows the review's wording. It needs the amendment date from the list file.
2. **Compare the whole old list with the new one at import, and suspend the clearances of changed entries.** This needs no stored fingerprint, but it depends on the previous list still being there. Only one older list is kept.
3. **Expire every clearance after a fixed time only.** It is simple, but it misses an amendment made the week after a clearance.

## Design

- **List import.** The importer stores `amended_on` on each name row. This is the latest `publicationDate` of the entry's `regulation` and `regulationSummary` elements.
- **`ListEntryFingerprints::for(entityKey)`.**
  - For `eu:{id}`, it reads the rows of the active EU list. It returns null when the entry is not on the list.
  - For `simulated:{name}`, it returns a fixed hash while the name is configured.
- **Columns on `sepa_screening_clearances`.** The new columns are `entity_fingerprint`, `review_due_at`, `suspended_at`, `suspension_reason`, `reviewed_at` and `reviewed_by`.
  - A clearance made before this change gets its fingerprint at the first review run. It does not get one from the moment of clearing, because that is not known.
  - Its due date is one year after it was made.
- **`ScreeningClearances`.**
  - Suspended clearances do not count.
  - `add()` stores the fingerprint and the due date.
  - `renew()` is guarded by the approval. It stores the current fingerprint, lifts the suspension and sets the next due date.
- **`ClearanceReview::run()`.** It runs after every list import that changed the list (before the customers are screened again), and every day at 02:15 (`sepa:review-clearances`). It does four things:
  - records a missing fingerprint;
  - suspends a clearance whose entry changed or whose review is overdue;
  - opens a case (`clearance_suspended` or `clearance_review_due`), once per clearance and event;
  - screens a suspended customer again.
- **Renewing.** A fourth approval action, `renew_clearance`, can be requested in two ways:
  - with the Renew clearance button on the case in the admin panel;
  - with `sepa:renew-clearance {id}`.

  The approval page names the clearance (`sepa_approvals.clearance_id`). The request keeps the fingerprint the operator reviewed. It is refused at approval if the entry changed again. After renewal, the open review cases of that clearance are resolved. The customer's open hit case for the same list entry is resolved too, because the renewal decides it. Then the customer is screened again.
- **An entry that left the list.** Its clearance is not suspended, because nothing can hit it. If the entry comes back changed, its fingerprint differs and the clearance is suspended then. A renewal cannot be asked for while the entry is off the list.
- **Settings.** `SEPA_CLEARANCE_REVIEW_MONTHS` defaults to 12. `SEPA_CLEARANCE_REVIEW_NOTICE_DAYS` defaults to 30.

## Testing

- An amendment, a new alias or a new birth date suspends the clearance. The customer is blocked again and a case opens. An unchanged list changes nothing.
- An old clearance without a fingerprint gets one and is not suspended.
- The review notice opens once. The overdue review suspends.
- Renewing needs two people. It is refused when the entry changed after the request. It lifts the suspension, and the customer is clear again.
- The importer stores the latest amendment date.

## After the final review

The final review found five problems. Each one now has a test that failed first.

- **Every clearance would have been suspended after deploy.** The lists already imported have no amendment dates, and the first list with dates would have changed every fingerprint. A list without amendment dates now gives no fingerprints. The importer reads such a list again, even when its file id is the same, so the dates arrive without a change of fingerprint.
- **A renewal could close a hit case about another name.** It now closes the customer's open hit case only when the case is about the same name and the same list entry. It writes the same evidence record as a decision on the case.
- **A clearance took the entry as it stood at the decision.** The entry may have changed between the hit and the decision. The fingerprint is now kept with the hit, on the payment's hit record and on the customer's screening row, and the clearance is made for that version. The next review suspends it if the entry moved on.
- **A request without a fingerprint skipped the change check.** A renewal cannot be asked for while the entry is off the list. A request that does not say which version was reviewed is refused at approval.
- **A renewal and a new list could cross.** After saving, the renewal reads the fingerprint again. When the entry changed meanwhile, the clearance is suspended again and the approval fails with a message.

The fingerprint now uses the names as screening compares them, with whether each one hits on its own. A correction of letter case or accents alone does not suspend a clearance, and a name that starts to hit on its own does.
