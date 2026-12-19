# SEPA sanctions: sponsored wallet sends and the accounts a customer controls

Step 2b of the sanctions work. It follows the freeze of step 2 and the business customers of step 5d.

## Why

The owner answered two open questions on 2026-12-19.

1. A send that we sponsor, from any user to the wallet of a listed person, counts as making funds available. We pay the network fee of every wallet send, so we must not build or broadcast such a send.
2. The accounts that a customer controls but does not own must be frozen with the customer's own accounts.

Wallet sends were not checked against the screening at all.

## Goals

- We refuse to prepare or broadcast a wallet send to a wallet address that belongs to a customer whose screening holds them.
- We refuse every operation we sponsor for a sender whose screening holds them: a send, a conversion and a relayed operation.
- Each refused send to a held customer opens one case for the operator.
- The freeze covers every account the customer controls in the app, and the operator learns about businesses the customer may control outside it.

## Non-goals

- Wallet addresses that are not registered with us. We cannot know who holds them.
- Crypto addresses named on a sanctions list. The European Union and United Nations lists rarely name them. A commercial list provider can add them later.
- Cards, the Bridge customer and agent wallets. Step 2 lists those for the operator.
- Operations that a user signs and pays for without our paymaster, through a public bundler. We do not sponsor them.

## Approaches

1. **Guards in the endpoints that sponsor (chosen).** Wallet prepare and submit cover both networks. The conversion prepare and the relayer submit are the two other places that hand out or broadcast an operation we pay for. The guard reads only our own tables. It adds one lookup by address and, when the address is ours, one read of the stored screening.
2. **A guard inside each preparer and submitter.** That is four places on two networks, and a missed one would leak.
3. **Freezing on chain.** The wallet is non-custodial, so we cannot.

## Design

### Who holds a customer

`CustomerScreening::blockingRow()` already says whether a customer is held. It returns the customer's own hit, open or confirmed, or the hit of the owner of a business in which the customer holds a SEPA account. Incoming SEPA money for such a customer is already frozen. The wallet guard uses the same answer.

### Sends

`SanctionsWalletGuard` (in the SEPA domain) has two checks.

- The sender check refuses a sender who is held. A confirmed customer is blocked already and never reaches it. It matters for an open hit, while the operator has not decided yet. The answer is 422 `SEND_NOT_AVAILABLE` with the text "Sends are not available on your account right now. Please contact support." It uses 422, as the other refusals of a send do, so that an older app shows the message instead of treating the answer as a sign-in problem.
- The recipient check looks up the address among our registered wallet addresses on the five networks. An EVM address is compared in lower case. A Solana address is compared exactly in PHP after the lookup, because the database may ignore case. Every row counts, the inactive signer included. When the holder of the address is held, the answer is 422 `RECIPIENT_NOT_AVAILABLE` with the text "Sends to this address are not available. Please contact support." A send from a customer to their own address is checked the same way.

Both texts are neutral. They never name sanctions, as step 3c requires.

Wallet prepare runs both checks before anything is reserved. Submit runs them again for a pending send, because the screening may have changed since prepare. A refused pending send is marked failed with the same code, so the app stops retrying it. The conversion prepare and the relayer submit run the sender check. An EVM operation built at prepare carries our paymaster's signature for about ten minutes, so the relayer submit is the place that stops it when the sender became held in between.

The recipient check opens a case `wallet_send_refused` for the operator. The case belongs to the held customer and names the sender, the network, the asset, the amount and the address. There is one open case per sender and held customer, so retries do not flood the queue. The case tells the operator to add the attempt to the report on the held customer's task when the hit is confirmed.

### The accounts a customer controls

In the app, a customer controls the accounts of a business organisation they own. Its owner creates each member with a password the owner sets, and the members' accounts open in the business. Step 5d already freezes every account of such a business, and incoming SEPA money for those accounts is held by the same rule. `SanctionsFreeze::accounts()` now gives that one list to the freeze and to the report balances.

A team that is not a business organisation is not controlled by its owner. Its members join by invitation with their own credentials, and the owner cannot move their money. Freezing those accounts would also send incoming SEPA money back, because the screening does not hold those members.

The `customer_frozen` case counts the businesses of other owners in which the customer is a member. The operator decides whether the customer owns, manages or represents one of them. If so, the operator enters the customer as a person of that business on the SEPA business customers page, which holds the business through step 5d.

## Rulings

- An open hit holds the recipient, as it already holds their incoming SEPA money. If this is wrong, a sender cannot pay a namesake until the operator decides.
- An open hit also holds the sender's sponsored operations, as it already holds their SEPA payments. If this is wrong, an innocent namesake cannot send from the wallet until the operator decides.
- Control in the app means owning a business organisation. Team roles such as accountant or operations manager are labels and give no access to another member's account. If this is wrong, a customer who controls a business outside the app is caught only once the operator enters them as a business person.

## Testing

- A send to the smart account, the signer or the Solana address of a customer with a confirmed hit is refused at prepare. Nothing is reserved and one case opens. A retry opens no second case.
- A send to a customer with an open hit is refused. A send to a customer whose hit was cleared goes through to the preparer.
- An EVM address typed in mixed case is still found. A Solana address typed in another case is not, on SQLite and on MariaDB alike.
- A sender with an open hit is refused before the preparer runs, at submit, at the conversion prepare and at the relayer submit.
- A pending send whose recipient became held is refused at submit, marked failed, and never broadcast.
- Confirming a customer leaves the accounts of a plain team they own alone and counts the businesses of other owners in which they are a member.
