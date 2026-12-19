# A fresh sanctions list and designations entered by hand (sanctions step 5a)

## Why

The legal review of 2026-12-18 (point M6) found two weak points. First, the system accepts a European Union list that is up to 48 hours old. Second, it depends on one public file that the Commission updates when it can. Our own customers must be checked immediately after a new or changed measure enters into force, and at least once every calendar day. The Commission says that compliance cannot depend on how fast it updates its consolidated list.

## Goals

- The person on call is paged at the first failed import, not after two days. They are paged again when the list becomes too old to use.
- A list older than 25 hours is not used. That is one calendar day plus one import window. Screening then answers "unavailable", so payments stop, as before.
- The list is imported every hour.
- An operator can enter a new designation from the Official Journal by hand. It is screened at once, for payments and for our own customers, and every customer is checked against it within a minute.

## Non-goals

- A commercial list provider that watches the Official Journal. That is the institution's decision.
- The United Nations list and the national list. Step 5c adds them.

## Decisions

- **Paging.** The import command pages through `SepaOnCall` from step 4a. It pages once per run of failures, and once more when the list becomes too old. A page that could not be sent is tried at the next failure. A successful import ends the run of failures.
- **Entries by hand.** A new table keeps them: the names, person or company, the birth dates in the list's own format, the Official Journal reference, a note, and who entered it. An entry is never deleted. It is retired with a note once the European Union list carries the designation, or if it was entered by mistake.
- **Who.** Any administrator can enter a designation, on the admin page or with `sepa:designation add`, because that only makes screening stricter. Only an administrator with the compliance officer role can retire one, and only on the admin page, because that makes screening looser.
- **Screening.** One wrapper around the screening provider checks the entries by hand first, and asks the provider only when no entry hits. It uses the same name matcher and birth date rule as the European Union list. A hit names the entry as `manual:<uuid>`. So a name on an entry hits even while the European Union list is too old, and every other name still gets "unavailable". (Changed after the final review: the first version asked only after a "clear" answer.)
- **Our customers.** The list version that customer results belong to includes the entries by hand. So a new entry makes every stored result out of date, and each customer is checked again before their next payment. The command `sepa:screen-customers --new-designations` runs every minute and checks every customer once for each new entry. The entry records when that check ran, so a crash only delays it. The command `sepa:designation add` runs the same check before it returns. (Changed after the final review: the first version used a queued job, which the queue would hand to a second worker after 90 seconds.)
- **Clearances and the evidence pack.** An entry by hand has a fingerprint, so a clearance against it is reviewed when it changes. The evidence pack shows its names, birth dates and reference.

## Approaches

1. **A wrapper around any provider, with its own table (chosen).** It works with the European Union list and with the simulated demo list. It does not touch the import of the European Union file.
2. **Rows in the names table of the European Union list.** Screening would stay as it is, but each import replaces the list, so the rows would have to be copied into every new list.
3. **A second list source with the same import code.** That suits files, such as the United Nations list in step 5c, not a few entries typed by an operator.

## Left to the builder

The texts, the admin page layout and the limits: up to 20 names of up to 500 characters, and a reference of up to 300 characters.

## After the final review

The reviewer found no critical problem. These changes came from the review:

- The entries by hand are checked before the provider, so a new designation is caught even while the European Union list is too old. A customer also stays on the entry until it is retired, instead of moving to a new case at whatever hour the European Union list carries the same person.
- A birth date that does not exist, such as 1975-02-30, and a range of years in the wrong order are refused. Each would have ruled out every customer with a verified birth date. The help text explains the "~" and the range forms.
- The customer check runs from the scheduler every minute instead of from the queue.
- The retire dialog says how many customers have a hit on the entry, and that each stays held until an operator decides the case.
- The pages to the person on call say what to run, and say so plainly when no list was ever imported. The evidence pack describes an entry by hand in plain sentences, with its days in Vilnius time.

Two points stay as they are, by decision. Retiring an entry does not clear the customers it hit, because each case needs a decision with a second approval. When the European Union list carries the same person after the entry is retired, the next check opens a case for that list entry too, because only an operator can confirm that it is the same person.
