# Releasing money whose freeze was confirmed (sanctions step 4b)

## Why

The legal review of 2026-12-18 (point M4) asks for a release action that needs the authority's permission. Today, once an operator confirms a freeze as a true match, the money stays frozen. But a release with a second approval would still credit it, and nothing would record that the Financial Crime Investigation Service allowed it. Funds frozen under sanctions law may be released only with that service's authorisation.

## Goal

A release of money whose freeze was confirmed needs the number of the authority's authorisation. The number is entered when the release is asked for. The approver sees it before approving. It is kept on the payment and in the audit row of the release, and the evidence pack names it.

## Non-goals

- Sending frozen money back to the payer. Frozen money is still never sent back, as before.
- Releasing part of a payment. The authorisation must cover the whole payment.
- Releasing money to a customer who is not clear now. Point M1 already refuses that, and it stays.
- Lifting a customer's freeze. That is clearing a customer hit, which already needs a second approval.

## Decisions

- **Where the rule lives.** The services that credit frozen money check it: the ordinary decision for SEPA payments and the release of SWIFT and T2 payments. The admin panel, the command line and the second approval all go through them, so no entry point can skip the rule.
- **When it applies.** Only when the payment carries the freeze decision of step 3c. Frozen money whose check is still open needs no authorisation, because a release then means the match was false.
- **Where the number comes from.** With the second approval on, the number is stored on the request and read from there at approval. A request stored without it is refused at approval. With the second approval off, the operator enters it with the decision.
- **What is kept.** The payment keeps the number, who recorded it and when. The audit row of the release keeps the number too.
- **Entry points.** The panel's Decide form shows a required field for the number when the freeze was confirmed. `sepa:decide` and `sepa:finventi-rail-action release` take `--authorisation=`. The approval page shows the number to the approver.

## Approaches

1. **Check in the services, keep the number on the request (chosen).** One rule for every entry point, and the approver sees exactly what will be recorded.
2. **Check only in the panel and the commands.** Less code, but a future entry point could skip it, which is how the release without a second approval happened before step 3a.
3. **A new payment status for confirmed frozen money, with its own release action.** Clearer in reports, but it touches every place that reads the status. Step 3c already chose the freeze decision on the payment instead.

## Left to the builder

The wording of the texts, the field label and the length limit of the number (100 characters, like the report reference of step 4a).

## After the final review

A fresh reviewer found no path that credits money whose freeze was confirmed without the number while the second approval is on. Two findings were fixed, each with a test that failed first.

- **A new number could be dropped.** When a request was already open, asking again with another number returned the old request, so the approver would have recorded the old number. Asking again with another number is now refused until the open request is withdrawn.
- **The approver was told to enter a number.** A request without a number now fails at approval with a text the approver can act on: refuse it, and ask again with the number.

Left for later:
- **Direct debit collections.** A collection held because the debtor matched the list cannot be confirmed as frozen yet, so its release asks for no number. Confirming a collection needs its own customer texts. This must be done before direct debit collections are switched on.
- **The second approval off.** A release and a freeze confirmation that run at the same moment can still cross. Production requires the second approval, and the environment check fails without it.
- **A SWIFT or T2 release that lost a race** still writes its audit row. This can only happen with the second approval off.
