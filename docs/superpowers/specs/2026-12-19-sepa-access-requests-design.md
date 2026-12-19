# SEPA screening records on an access request (sanctions step 5b)

## Why

The legal review of 18 December 2026 (point S6) accepts that the automatic data export leaves out sanctions screening records. It does not accept a permanent refusal. A customer may ask for all personal data we hold about them, and each request has to be decided on its own.

Lithuanian anti-money-laundering law removes the right of access only for data given to the Financial Crime Investigation Service or a supervisor. A cleared false hit was never reported, so it normally has to be shown.

## Goals

- The automatic export says that compliance records are not included, and that a full request goes to the data protection officer. The note appears only while SEPA is on, so the Zelta export does not change.
- The data protection officer opens an access request for a customer in the admin panel.
- The officer downloads the customer's screening records for review: screening results and their history, clearances, and sanctions cases. Each record says whether it was reported to the Service.
- The data protection officer proposes a decision with a note. A compliance officer agrees, or sends it back with a note. Both are recorded.
- After the decision, the data protection officer downloads the customer's copy. It holds only what the decision allows.

## Non-goals

- Sending anything to the customer. The data protection officer answers the customer outside the system.
- The anti-money-laundering records of other domains.
- Deadlines for answering an access request.

## Decisions

- **Role.** A new role, `data_protection_officer`. The page is open only to an administrator with that role or with the compliance officer role, because it shows sanctions findings.
- **Outcomes.** Three outcomes: show everything; show everything except records tied to a report sent to the Service; show nothing. Showing nothing needs a note that names the legal reason.
- **Two people.** The data protection officer proposes, and a compliance officer agrees. They must be two different people. This does not depend on the general second-approval switch, because the law asks for a joint decision.
- **Records.** Customer screening results, their history, clearances on the customer, and the customer's sanctions cases. A case counts as reported when its report task has a sent date.
- **Evidence.** A new table keeps each request and its decision. Rows are never deleted and have no foreign key to users. Every download writes an audit row.

## Approaches

1. **Its own request table with a two-step decision (chosen).** It is simple and always needs two people.
2. **The existing second-approval flow.** It would follow the general switch, which can be off, and its subjects are payments, customers and clearances, not requests.
3. **A command only.** The data protection officer is not expected to use a server console.

## Left to the builder

The texts, the page layout, and the shape of the downloaded files (JSON, like the automatic export).

## After the final review

The reviewer found no critical problem. These changes came from the review:

- A record counts as tied to a report when it names a list entry that any report of this customer named, sent or still due. That includes a report on money that arrived for a frozen customer. Records without a list entry, such as the freeze, follow the customer's own reports.
- The copy for the customer is made when the compliance officer agrees, and kept. A later download gives the same copy. The compliance officer cannot agree when the records changed after the proposal.
- A proposal that would show the customer a hit that nobody has decided yet is refused, unless it shows nothing.
- The copy for the customer uses words instead of stored codes, and leaves out list entry numbers.
- The role can be taken away with `user:demote`, and the staff role audit lists it.

Deferred, and listed in the pull request: carrying the proposal into the agree dialog so that a second proposal cannot be agreed to unseen, the invitation check of the general second approval, the address of the data protection officer in the example environment files, the export note while SEPA is off but records are kept, and which other case types count as the customer's cases.
