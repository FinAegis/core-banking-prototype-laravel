# SEPA sanctions: a second approval for the decisions that release money

This is step 3a of the sanctions work. It follows the legal review of 2026-12-18, point M8. The review itself stays outside the repository.

## Why

Today one administrator can do four things alone:
- release frozen incoming money;
- send a held outgoing payment;
- clear a customer hit;
- create a clearance.

On the command line, the operator is named only by `--operator-email`, so anyone with shell access can type an administrator's email. The supervisor expects two people for such decisions, separate duties, and evidence of who checked what.

## Goals

- These decisions take effect only after a second person approves them. That person is a different administrator who also holds the `compliance_officer` role, and they approve in the admin panel, where sign-in is real.
- The command line can only prepare a request. The review allows this.
- The request and the approval each keep who made them, when, through which channel, and the note. A refused approval keeps the reason.
- The services themselves refuse these decisions without an approval, so a new entry point cannot skip it.

## Non-goals

- Confirming a customer hit, freezing a payment, rejecting a payment and revoking a clearance stay one-person actions. Each of them is the stricter choice.
- The clearance review when a list entry changes (M7) is step 3b. The customer texts and the time limits (S1, S2) are step 3c.

## Approaches

1. **An approvals table, with the services refusing without an approval (chosen).** It needs one queue and one panel page. Every entry point turns into "request", and one executor runs the action after approval. The guard in the services catches any path that was missed.
2. **A "pending approval" status on each payment and on the customer screening row.** It fits the payment flow, but it needs one more status in many places, including the payment state machine, and it does not cover the customer hit in the same way.
3. **Approval only in the panel, with no guard in the services.** It is less code, but a command or a later entry point could still act alone.

## Design

### Table `sepa_approvals`

The table has these columns:
- `uuid`;
- `action`: one of `release_frozen`, `send_held` or `clear_customer_hit`;
- `sepa_payment_id` or `customer_user_id`, and `subject_key` (`payment:<id>` or `customer:<id>`);
- `note`;
- `requested_by` and `requested_via` (`panel` or `console`);
- `status`: `pending`, `executing`, `approved`, `rejected` or `failed`;
- `decided_by`, `decision_note`, `error` and `decided_at`;
- the timestamps.

A unique index on (`action`, `subject_key`, `pending_marker`) allows one open request per action and subject. The table has no foreign key to users, so it is kept as evidence.

Creating a clearance is part of `send_held` (the payee is cleared) and of `clear_customer_hit`, so it needs no action of its own.

### Service `SepaApprovals`

- `request(action, subject, note, requester, via)`
  - The requester must be an admin, and the action must apply to the subject now.
  - If the same request is already open, that request is returned.
  - An audit row is written.
- `approve(approval, approver, note)`
  - The approver must be an admin with `compliance_officer` and must not be the requester.
  - A conditional update claims the request (`pending` to `executing`).
  - The executor then runs the action with the approver as the operator. The approval's note is passed on.
  - On success the status becomes `approved`. If the service refuses (for example, because the payee is not clear now), the status becomes `failed`, the message is kept, and nothing moves. The refusal is shown to the approver.
- `reject(approval, operator, note)`: a compliance admin rejects a request, or the requester withdraws their own.
- `assertApproved(approval, action, subject)`: the guard inside the services. While `sepa.four_eyes_required` is on, it refuses unless the approval is `executing` and matches the action and the subject.

### Where the guard sits

- `SepaOperatorActions::decide`: "credited" on a frozen incoming payment, and "sent" on a held outgoing one.
- `FinventiReceivedCredits::release` and `FinventiDirectDebitCollections::release`.
- `FinventiSwiftPayments::decideHeld` with "sent".
- `CustomerScreening::decide` with "cleared".

Each of these gains an optional last parameter, `?SepaApproval $approval = null`.

### Entry points

- **Panel "Decide" action.** These outcomes become a request, and the notice says who approves it. Other outcomes run at once, as before.
- **`sepa:decide`, `sepa:finventi-rail-action release` and `decide-held … sent`, `sepa:customer-hit … cleared`.** These create a request with `requested_via = console` and print where it is approved.
- **New admin page "SEPA approvals".** It lists open requests with the action, subject, requester, channel, note and age. It has Approve and Reject buttons, and Approve is shown only to someone who may approve.
- **`user:promote --role=compliance_officer`** grants the role.

### Switch

`SEPA_FOUR_EYES_REQUIRED` defaults to true. While it is off, every entry point acts at once, as before. `ops:verify-env` fails a production setting that turns it off. Tests turn it off in `tests/TestCase.php`, as they do for the identity check, and the tests of this step turn it back on.

Ruling: the approver must hold both `admin` and `compliance_officer`. Until a second person holds both, nothing that needs approval can be released. If this is wrong, a small team waits until it appoints a compliance officer.

## Testing

- The panel and each command create a request and move no money. Approval by a second compliance admin then runs the action, and the approval row names both people.
- The requester cannot approve their own request. An admin without the compliance role cannot approve. A user who is not an admin cannot request.
- When a service refuses during approval, the row is marked failed, the message is kept and no money moves.
- Rejecting a request moves nothing.
- Calling a guarded service method without an approval is refused while the switch is on.
- A second request for the same action and subject returns the open one.
- `ops:verify-env` fails the switch turned off in production.

## After the final review

A fresh reviewer found no path that skips the approval. These findings were fixed, each with a test that failed first:

- An approval whose worker died stayed in `executing` and blocked the subject. The panel now shows running approvals under "open". A compliance administrator can close one as unfinished after 15 minutes, once they have looked at the payment.
- A request to clear a customer hit was not tied to the hit. It now keeps the list entry, the matched name and whether the hit was confirmed. The approval is refused if any of them changed.
- A command line request names its requester only by email. That administrator now confirms the request in the signed-in admin panel before anyone can approve it. An approver who invited the requester, or was invited by them, is refused.
- A SWIFT approval that lost a race to a one-person refusal was recorded as approved. After the decision runs, the approval now checks that the payment changed as intended. Otherwise it is recorded as failed.

These minor findings are deferred:
- The guard trusts the approval object in memory and does not read it again from the database. No current path passes it anything else.
- When a request already exists, a second requester's note is not kept. The claim step writes no audit row. The service audit rows and the clearance do not carry the approval id.
- Nothing refuses a requester or approver who is the payer, the payee or the customer.
- Some tests check counts of audit rows, not their contents.

Not settled in software: one person with two administrator accounts that were not invited by each other. That is an account control, and the staff role review covers it.
