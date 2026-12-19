# SEPA sanctions: sponsored wallet sends and the accounts of owned teams

Step 2b of the sanctions work. It follows the freeze of step 2 and the business customers of step 5d.

## Why

The owner answered two open questions on 2026-12-19.

1. A send that we sponsor, from any user to the wallet of a listed person, counts as making funds available. We pay the network fee of every wallet send, so we must not build or broadcast such a send.
2. The accounts of a team that the customer controls but does not own must be frozen with the customer's own accounts.

Step 5d already freezes every account of a business organisation that the customer owns. Other teams that the customer owns are not covered yet. Wallet sends are not checked against the screening at all.

## Goals

- A confirmed customer's freeze covers every account of every team the customer owns, whatever kind of team it is.
- We refuse to prepare or broadcast a wallet send to a wallet address that belongs to a customer whose screening holds them.
- We refuse to prepare or broadcast a sponsored send for a sender whose screening holds them.
- Each refused send to a held customer opens one case for the operator.

## Non-goals

- Wallet addresses that are not registered with us. We cannot know who holds them.
- Crypto addresses named on a sanctions list. The European Union and United Nations lists rarely name them. A commercial list provider can add them later.
- Cards, the Bridge customer and agent wallets. Step 2 lists those for the operator.

## Approaches

1. **A guard in the wallet send endpoint, at prepare and at submit (chosen).** Both networks pass through the same two places. The guard reads only our own tables. It adds one lookup by address and, when the address is ours, one read of the stored screening.
2. **A guard inside each preparer and submitter.** That is four places on two networks, and a missed one would leak.
3. **Freezing on chain.** The wallet is non-custodial, so we cannot.

## Design

### Who holds a customer

`CustomerScreening::blockingRow()` already says whether a customer is held. It returns the customer's own hit, open or confirmed, or the hit of the owner of a business in which the customer holds a SEPA account. Incoming SEPA money for such a customer is already frozen. The wallet guard uses the same answer.

### Sends

`SanctionsWalletGuard` (in the SEPA domain) has two checks.

- The sender check refuses a sender who is held. A confirmed customer is blocked already and never reaches it. It matters for an open hit, while the operator has not decided yet. The answer is 403 `SEND_NOT_AVAILABLE` with the text "Sends are not available on your account right now. Please contact support."
- The recipient check looks up the address among our registered wallet addresses. An EVM address is compared in lower case, and a Solana address exactly. Every row counts, the inactive signer included. When the holder of the address is held, the answer is 422 `RECIPIENT_NOT_AVAILABLE` with the text "Sends to this address are not available. Please contact support." A send from a customer to their own address is checked the same way.

Both texts are neutral. They never name sanctions, as step 3c requires.

Prepare runs both checks before anything is reserved. Submit runs them again for a pending send, because the screening may have changed since prepare. A refused pending send is marked failed with the same code, so the app stops retrying it.

The recipient check opens a case `wallet_send_refused` for the operator. The case belongs to the held customer and names the sender, the network, the asset, the amount and the address. There is one open case per sender and held customer, so retries do not flood the queue. The case tells the operator to add the attempt to the report on the held customer's task when the hit is confirmed.

### Owned teams

`SanctionsFreeze::accounts()` gives the accounts the freeze covers. They are the customer's own accounts and every account of every team the customer owns. The freeze, the report balances and the evidence pack use this one list. The evidence pack lists the accounts that other members hold in a team the customer owns but that is not a business organisation.

The `customer_frozen` case also counts the teams of other owners in which the customer is a member. The operator decides whether the customer controls one of them outside the app. If so, the operator enters the customer as a person of that business on the SEPA business customers page, which holds the business through step 5d.

## Rulings

- An open hit holds the recipient, as it already holds their incoming SEPA money. If this is wrong, a sender cannot pay a namesake until the operator decides.
- An open hit also holds the sender's sponsored sends, as it already holds their SEPA payments. If this is wrong, an innocent namesake cannot send from the wallet until the operator decides.
- Control in the app means owning the team. Team roles such as accountant or operations manager are labels and give no access to another member's account. A member's own accounts are frozen already, because they are held in the member's name. If this is wrong, a member who controls a team outside the app is caught only once the operator enters them as a business person.

## Testing

- A send to the smart account, the signer or the Solana address of a customer with a confirmed hit is refused at prepare. Nothing is reserved and one case opens. A retry opens no second case.
- A send to a customer with an open hit is refused. A send to a customer whose hit was cleared goes through to the preparer.
- An EVM address typed in mixed case is still found.
- A sender with an open hit is refused before the preparer runs.
- A pending send whose recipient became held is refused at submit, marked failed, and never broadcast.
- Confirming a customer freezes the accounts that other members hold in a team the customer owns. The report balances list them, and the evidence pack names them.
