# SEPA sanctions step 3c: neutral customer texts and check deadlines

Date: 2026-12-19. Owner approval: the sanctions project as a whole (2026-12-18). This step covers points S1 and S2 of the legal review of 2026-12-18.

## Why

The legal review found two problems with what the customer sees.

- **S1.** While a check is open, the payment page names sanctions as the reason. A possible match often turns into an anti-money-laundering suspicion. Once a report is made, naming the reason could count as tipping off, and it also helps a listed person avoid the check through another provider. After a decision, the customer should get a clear and honest message. If the money stays frozen, they should be told the legal basis and how to ask for an authorisation.
- **S2.** A held or frozen payment has no time limit, and the customer hears nothing while it waits. The Bank of Lithuania expects a typical check to take no more than three days, and the customer must be kept informed when it takes longer.

## Goals

- While a check is open, every customer text says "a compliance check" and never names sanctions. It gives the usual time and the support address.
- A stopped payment says that it was stopped for legal reasons.
- A frozen incoming payment that an operator confirms as a true match gets a decision. The operator chooses the customer message. The default says that the money is frozen under European Union sanctions law and that the customer can ask the Financial Crime Investigation Service for an authorisation. The other choice says only that the money is held for legal reasons. The compliance officer uses it when a report makes even that unsafe.
- The exception queue shows how many working days each case has waited.
- After one working day, the case is escalated. After three working days, an alert is raised and the customer gets a neutral email that the check is taking longer.

## Non-goals

- Customers whose whole account is frozen. Their access is blocked, and the compliance officer writes to them directly.
- The hold on a direct debit collection (`credit_hold`). It has no status of its own and no customer page yet. It is left for later.
- New fields in the payment API. Only the API documentation wording changes.

## Approaches

1. **Case-based deadlines in the five-minute scan, and a decision action for frozen money (chosen).** The `screening_hit` case is opened when a payment is held or frozen, so its age is the waiting time. The existing scan already runs every five minutes. A frozen payment confirmed as a true match closes its case, so the clock stops.
2. **Timestamps on the payment.** This needs a new column on every rail, and the case already carries the time.
3. **Texts only.** It fixes S1 but leaves a true match's case open forever. With S2, the alert would then fire forever.

## Design

- **Texts.**
  - The payment page says "held for a compliance check" for both held and frozen payments. It adds that most checks finish within three working days, and gives the support address (`brand.support_email`).
  - After three working days without a decision, the page also says that the check is taking longer than usual.
  - The reason texts for `RR04` and `LEGL` say that the payment was stopped for legal reasons.
  - The API documentation describes held and frozen as a compliance check, which may concern sanctions or fraud.
- **Freeze decision (`SepaFreezeDecisions::confirm`).**
  - It takes an incoming payment that is frozen, an admin operator, a note, and the notice: `sanctions` or `legal_reasons`.
  - It records `metadata.freeze_decision` (notice, operator, time), closes the payment's open `screening_hit` cases, and writes an audit row.
  - Running it again on a decided payment changes the notice and is audited too. The money stays frozen.
  - It needs no second approval, because it releases nothing.
  - The payment page shows the chosen notice.
  - Entry points are an admin action on the payment ("Confirm the freeze") and `sepa:confirm-freeze`.
- **Deadlines (`HeldPaymentDeadlines::run`, from `sepa:scan-exceptions`).**
  - It looks at open `screening_hit` cases whose payment is held or frozen without a decision.
  - Working days follow the TARGET calendar. A deadline falls at the same time of day, one or three working days after the case opened.
  - After one working day, a case note says the check is overdue, and a warning is logged. This happens once per case.
  - After three working days, a critical alert is logged, and the customer gets one neutral email that names no reason. This also happens once per case. A failed email is tried again at the next scan.
  - Both limits are settings: `SEPA_CHECK_ESCALATE_WORKING_DAYS` (1) and `SEPA_CHECK_ALERT_WORKING_DAYS` (3).
- **Queue column.** The admin exception queue shows "Working days open" for open cases, in amber from the first limit and red from the second.

## Testing

- The held page has no word "sanctions" and shows the usual time and the support address. A frozen page does the same.
- A stopped payment's reason says legal reasons.
- Confirming a freeze closes the case and shows the chosen notice. A held payment, or a payment that is not frozen, is refused.
- A case gets one escalation note after one working day and one alert and one email after three. A weekend does not count. A decided freeze stops it.
- The queue shows the working days.

## After the final review

The final review found four problems. Each one now has a test that failed first.

- **A change of the message could switch "legal reasons" back to "sanctions".** The admin form now opens with the message chosen before. The command needs `--notice`, with no default.
- **A freeze could be confirmed while a release waited for its approval, or while a release ran.** It is refused while a release request is open, and the status is checked again under the row lock. Whoever approves a later release sees that the freeze was confirmed as a true match.
- **Any admin could choose the message.** Only an administrator with the compliance officer role can, because that person knows whether a report was made.
- **A blocked customer would have got the email.** They cannot open the payment page, and the compliance officer writes to them directly. The case gets a note instead.

The "Working days open" column is now shown only for sanctions cases of held money, because other cases may stay open on purpose.

