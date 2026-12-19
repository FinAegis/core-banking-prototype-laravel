# SEPA screening of business customers' owners, managers and representatives

Sanctions step 5d from the legal review of 18 December 2026, point M5.

## Why

The review found that screening checks only the person on the user record. For a business customer it does not check the company, its beneficial owners, its managers or its representatives. The law freezes funds that a listed person owns or controls, not only funds in that person's name (Regulation (EU) No 269/2014, Article 1(i)-(j) and Article 2(1); Law No. IX-2160, Article 6¹). The Bank of Lithuania and the Financial Crime Investigation Service require checks of representatives, managers, the ownership structure and beneficial owners (Resolution No. 03-98, points 26 and 27; Order No. V-191, point 5.4). A hit on an owner or controller must count as a hit on the customer.

## What we found in the code

- A business customer registers with `is_business_customer`. The user gets the role `customer_business`, and their personal team becomes a business organisation (`teams.is_business_organization`, `business_registration_number`, `business_details`). The registering user owns the team (`teams.user_id`).
- Members added by the business (`TeamMemberController`) also get `customer_business`. Their current team is the business team, and accounts they open carry its `team_id`.
- SEPA screening works per user. `CustomerScreening::subjects()` lists the names screened for a user, and `subjects_hash` makes a stored result stale when they change. Every money gate calls `CustomerScreening::status(User)`.
- Nothing stores the legal name, the owners, the managers or the representatives of a business. `customer_risk_profiles.beneficial_owners` exists but nothing writes it.

## Goals

- Keep the business details of each business organisation: its legal name, registration number and country, and its beneficial owners, managers and representatives with their birth dates.
- Screen the company name and every one of those people whenever the business customer is screened: every day, after every list change, and when the details change.
- A hit on any of them is a hit on the business customer, with everything that follows today: payments stop, money in is frozen, a case and a report task open, and a confirmed hit freezes the business.
- SEPA stays closed to a business until an operator has entered and checked its details.

## Non-goals

- A business onboarding flow for customers. Operators enter the details from the company register and the documents the business gives them.
- Matching by registration number. It needs the identifiers of the lists, which are not imported yet.
- The name on a business customer's payments and payee check answers. It is still the verified person; a later step can use the legal name.
- Team accounts of a personal team, and an account a member holds in someone else's business, beyond what the status rule below covers.

## Approaches

1. **Screen the business under its owner (chosen).** The owner of the business team is the business customer. Their screening subjects gain the company name and the business people. A member of the business gets the owner's status as well as their own. Everything that exists for customers (cases, decisions, clearances, reports, evidence, the freeze) works unchanged, because the hit is the owner's.
2. **A separate screening result per business.** A new result table, case type, decision command, report and freeze path for teams. It models the company as its own customer, but it doubles every path that steps 1 to 4 built and tested.
3. **Refuse SEPA to business customers.** The smallest change, but it leaves the duty open for every institution that has business customers.

Approach 1 gives the required effect with the paths that already passed review. Its cost is that a hit on the business blocks its owner, and that a member's personal SEPA account is blocked while their business is. Both fail closed.

## Decisions

- **Who is the business customer.** The owner of a team with `is_business_organization`. A user who owns more than one business is screened for all of them.
- **What is kept.** `sepa_business_profiles` (one row per business team): the legal name, the registration number, the country, and who checked the details and when. `sepa_business_persons`: the role (beneficial owner, manager or representative), the name, the birth date, the share of ownership for an owner, and the country. A person is never deleted. Removing one sets `removed_at` and `removed_by`, so the evidence of who was screened stays.
- **What is screened.** The owner's verified identity and display name as today, then the legal name of each business they own (no birth date), then each person in force with their birth date. The first hit wins, as today. The subject's source names what hit (`business` or `business_person`), and the case and the evidence pack say which person of which business it was.
- **Members.** `status()` of a user combines their own result with the status of the owner of every business team in which they hold an account with a SEPA IBAN. Blocked wins over unavailable, and unavailable over clear.
- **The gate.** `SepaIdentityCheck::passed()` also needs, for every business team the user owns or belongs to, checked details with at least one beneficial owner or manager in force. Otherwise SEPA refuses with `ERR_SEPA_016`, and the wallet page explains it. The demo and `SEPA_REQUIRE_IDENTITY_CHECK=false` skip it, as they skip the identity check.
- **Changes.** Any change of the details (a person added or removed, the legal name changed) changes `subjects_hash`, so the stored result is stale. The service screens the owner at once after the change.
- **The freeze.** A confirmed hit on the owner freezes the owner as today, and also every account that carries the team id of a business they own.
- **Who enters the details.** Any admin, in a new panel page "SEPA business customers". Checking the details is a separate action, recorded with the operator and the time. Every change writes an audit row.

## Left to the builder

- Page layout and labels, in plain sentences.
- The exact refusal text of `ERR_SEPA_016` for the API and the wallet page.

## Calls made while building

- A birth date that an operator enters for a person of the business counts as verified, because staff copy it from the documents. It narrows a match the same way as a birth date from an identity check.
- SEPA closes with `ERR_SEPA_016` for every business the user acts for: one they own, one they joined, and one in which they hold an account. A member of a business that is not checked yet cannot use a personal SEPA account either. This is stricter than needed, and it is the safe side while business onboarding is done by hand.
- The daily screening also checks the owner of a business when only a member holds its SEPA account. Without it the owner would be checked only when a payment happens.
- The evidence pack writes the country of registration as a name (Lithuania), and the share of ownership without trailing zeros (60 percent).
- An entry by hand no longer says it came from the Official Journal in the evidence pack, because since step 5c it may come from another list.

## After the final review

Fixed, each with a test that failed first:

- Money that arrives at a member's account after the owner of the business was confirmed now gets the one-day report deadline of a frozen account, like money for the confirmed customer. The case keeps the list entry of the owner's hit and the owner's id, on the SEPA and the Finventi paths. The evidence pack says which business the account belongs to and that its owner matched the list.
- Any change to the details of a checked business (company details, a person added or removed) clears the check. SEPA closes until an operator marks the details as checked again.
- The share of ownership must be a plain number with at most two decimals. A value such as 1e2 no longer reaches the bcmath functions.
- A cleared name of the owner no longer covers a person of the business with the same name. The allow-list key of a business subject carries the business or the person, and the keys of the identity and display names stay as they were.
- The evidence pack of the owner lists the IBANs of business accounts that members hold.

Calls on what the reviewer set aside:

- An instant payment may wait for the owner's screening after a list change. The daily screening now checks owners too, so this happens only right after a list change. If it is too slow, an instant payment may time out and be refused, which is the safe side.
- The record copy of an owner may show the name of a person of the business who hit. The owner gave us those names, and the data protection officer and a compliance officer decide each copy together.

Deferred:

- Incoming money to a business whose details are not checked yet is screened only on the owner's own names. Every new IBAN is behind the identity check, so this concerns only IBANs given out before this change. Before SEPA goes live, check that no business account has an IBAN without checked details.
