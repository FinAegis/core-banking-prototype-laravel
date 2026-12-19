# SEPA sanctions reports and the on-call page (sanctions step 4a)

Legal review of 2026-12-18, points M4 and S7. Step 4b covers the last part of M4: a release of money confirmed as frozen will need the number of the authority's authorisation.

## Why

When a payment or a customer is held because of a sanctions hit, the institution has to tell the Financial Crime Investigation Service. The deadline is two working days after the disposal of funds is suspended. When an account that is already frozen receives money, the authority has to be told without delay.

The software kept no record of this. The operator notes said "report it to the authority", with no due date, no record of the report and no reference from the authority.

The European Commission also expects a customer check to be finished without waiting for the next business day. A new customer hit only went to the queue, where nobody may look until morning.

## Goals

- Every sanctions hold gets a report task. The task opens when the hold starts, not when the hit is confirmed. The legal review explains why: a hold while a check is open may already count as a suspension.
- The task's due time is the end of the second Lithuanian working day after the day the hold started. Money that arrives for a customer whose hit is already confirmed gets one working day.
- The compliance officer records when the report was sent and the authority's reference number. An anti-money-laundering report reference can be added. A task can also be closed without a report, with a reason.
- On the working day before the due day, the task is escalated. When it is overdue, it is escalated again.
- The compliance officer can download an evidence pack. It holds the customer's identity data, the list entry, the amounts on the freezing date and today, the type of funds, the decisions and the timeline.
- A new customer hit, money arriving for a frozen customer, an escalation and an overdue report page the on-call person. The page goes to an email address that the institution's paging tool turns into an alert, and to the critical log.

## Non-goals

- Sending the report to the authority. The authority's channel and form (Government Resolution No. 535) are not known, and the report is sent by the institution.
- The anti-money-laundering report workflow and its deadlines. Only its reference is kept here.
- Money that reaches a frozen account by another channel than SEPA (a card refund, for example). The customer freeze case already tells the operator to report it.
- A new payment status for a payment confirmed as frozen. Step 3c added the freeze decision, which the payment page, the admin panel and the approval page already show.

## Decisions

- **Opening.** The five-minute scan (`sepa:scan-exceptions`) opens a task for every sanctions case of a payment (`screening_hit`) and of a customer (`customer_screening_hit`) that has no task yet. It looks at open cases and at cases opened in the last day. The hold time is the opening time of the case. This catches every rail without touching each of them. The delay of a few minutes does not matter for a two-day deadline.
- **Kinds.** `payment_hold` is a payment held or frozen by a hit. `customer_hit` is a customer's hit. `frozen_account_credit` is a payment for a customer whose hit was already confirmed.
- **Calendar.** Lithuanian public holidays under Article 123 of the Labour Code are not working days. They are 1 January, 16 February, 11 March, Easter Monday, 1 May, 24 June, 6 July, 15 August, 1 and 2 November, and 24, 25 and 26 December. Easter Sunday and the two Sunday holidays are never working days. Days are counted in Vilnius time.
- **Due time.** The due time is the end of the second working day after the day the hold started, at 23:59 Vilnius time. A hold on Saturday is due at the end of Tuesday. For `frozen_account_credit`, the due time is the end of the next working day. Both numbers are settings.
- **Escalation.** The escalation comes at 09:00 Vilnius time on the last working day before the due time. When that time has passed already, it comes at once. A case for money arriving at a frozen account is therefore escalated as soon as it opens.
- **Closing on clearance.** When a check finds no match, the task closes by itself. For a payment, that means the money was credited or sent. For a customer, it means the hit was cleared. The task keeps a note of this. A payment that was rejected or returned keeps its task, because an attempt by a listed person may have to be reported. The lawyer may decide that every hold must be reported. In that case, `SEPA_REPORT_CLOSE_WHEN_CLEARED=false` keeps every task open until the compliance officer closes it.
- **Amounts.** When the task opens, it keeps the amounts at that moment. For a payment, this is the payment amount. For a customer, it is the balance of each account. The task also keeps the amounts at the moment the customer is confirmed and frozen. The pack shows these amounts and today's amounts.
- **Who.** Only an administrator with the compliance officer role can record, close or download a task. These are the same people who approve releases. Each action writes an audit row.
- **Page.** `SEPA_ON_CALL_EMAIL` receives a short email with no personal data. It says what happened and gives the link to the admin page. The critical log gets the same line, which also reaches Slack when Slack is set. The environment check warns when SEPA is on and the address is empty.
- **Privacy.** The new table is a compliance record kept after the account is deleted. It is not exported, like the other sanctions records.

## Approaches considered

1. **Open the task inside each rail when it holds money.** This gives the exact moment, but it needs eight call sites and is easy to miss on the next rail.
2. **Open the task from the scan (chosen).** One place covers every rail and also catches a hold that was opened and closed within minutes.
3. **Open it from a model event on the case.** This has one place and no delay, but it hides work inside a save, and a failure there would undo the hold.

## Left to the builder

- The texts of the pack, the page and the admin labels, in plain sentences.
- The command shape: `sepa:report list|pack|sent|close`.

## After the final review

A fresh reviewer found two critical and four important problems. Each one now has a test that failed first.

- **A true match could close by itself.** A blocked direct debit has a case but no payment. A collection is settled while its money is still held. Both looked like a release. A task now closes by itself only on positive evidence. For a payment, this is a recorded release by an operator, meaning a credit or a send. For a customer, it is a clearance that was never confirmed. A task for money for a frozen customer, and a task without a payment of ours, never close by themselves.
- **A customer confirmed and then cleared closed as "not the listed person".** The freeze stays until it is lifted, so the task now stays open.
- **Money for a frozen customer by SWIFT or T2 had no case, so it had no task.** The rail now opens a sanctions case for it.
- **A page that failed was lost.** Each page now waits on the task until it is sent, and every scan tries again. The log and the email are tried separately. One failing task no longer stops the others. The report step runs even when an earlier step of the scan fails.
- **Correcting a report overwrote the time it was sent.** The admin form now asks for the time, in Vilnius time. A correction without a time keeps the time recorded before.

The first run on a system with old cases is handled too. More than three pages in one scan become one page. A customer hold found long after it started gets no amounts, because today's balances are not the amounts on the day of the hold. Closed cases of the last week, and older cases whose money is still held, also get a task.

Left for later:
- Amounts are divided by 100 for every currency. This is wrong for a currency without two decimals.
- The task list shows customer names to every admin who can open it. Only the compliance officer can act on a task or download its pack.

