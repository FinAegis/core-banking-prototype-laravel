# Lepo Cards Operator Runbook

This runbook is for operators. It explains how the Lepo Finance virtual cards are switched on, how money moves onto and off a card, and what to do when a top-up or a withdrawal stops for an operator.

Lepo Finance is the first card provider. The card issuer is Interlace and the identity checks run at SumSub, both through Lepo. The code is in `app/Domain/CardIssuance/`, and the Lepo part is in `Providers/Lepo/`. The partner documentation and the keys are kept outside this repository. Never commit them.

## Switches

The settings are in `config/cardissuance.php`.

| Variable | Default | What it does |
|---|---|---|
| `CARD_PROVIDERS_ENABLED` | empty | The list of card providers that are on. Empty means cards are off. Zelta sets `lepo`. |
| `CARD_PROVIDER_LEPO_PILOT_ONLY` | `true` | Offers Lepo cards only to the users in the pilot list. |
| `CARD_PROVIDER_LEPO_PILOT_USERS` | empty | The pilot list. |
| `CARD_TOPUPS_ENABLED` | `false` | Turns on "Add to card". Keep it off until Lepo has confirmed the money path. |
| `CARD_WITHDRAWALS_ENABLED` | `false` | Turns on "Send to wallet". It also needs `LEPO_WITHDRAWAL_CHAIN_CODES`. |
| `LEPO_WITHDRAWAL_CHAIN_CODES` | empty | The networks that can carry a withdrawal. The values come from the read-only pilot probe. A network without a code is not offered. |
| `CARD_LEPO_KYC_PAGE` | `ours` | Which identity-check page the app opens. `ours` is our page with the SumSub web SDK. It needs zelta.app on Lepo's SumSub allow list. `lepo` is Lepo's own hosted page, which works on any domain. The status then arrives by webhook. While the app waits on the kyc step, the onboarding state also reads the status from Lepo, at most once every 30 seconds per cardholder. A pending answer from Lepo is not taken as a submission. Change it with `config:cache`; no deploy is needed. |
| `LEPO_API_KEY`, `LEPO_WEBHOOK_SECRET` | empty | The credentials. They belong in the server's environment only. |

While the pilot is on, top-ups and withdrawals are offered only to pilot users. Do not set `CARD_ISSUER=lepo`. That switch belongs to the older card issuers.

The card fees are set with `LEPO_CARD_ISSUANCE_FEE_CENTS`, `LEPO_CARD_MONTHLY_FEE_CENTS` and `LEPO_CARD_TOPUP_FEE_FRACTION`.

## Webhook

Lepo sends its events to `POST /api/v1/webhooks/lepo`. Each request is signed and checked with `LEPO_WEBHOOK_SECRET`. A repeated event is recorded once in `processed_webhook_events` and is then ignored.

## Production API rule

There is no Lepo sandbox. Against the production Lepo API, run read-only checks only. Never test a money call by hand.

## Top-ups ("Add to card")

A top-up waits for a USDC deposit, converts it to US dollars and loads the dollars onto the card. The statuses are `awaiting_deposit`, `deposit_received`, `converting`, `loading` and `completed`. A top-up can also end as `cancelled`, `expired` or `failed`.

The `AdvanceLepoTopUps` job runs every minute and on deposit webhooks. It does nothing while `CARD_TOPUPS_ENABLED` is off.

The smallest top-up comes from Lepo's live quote. It must leave 5 US dollars on the card after every fee. A first top-up also covers the issuance fee and the first monthly fee. An amount below it is refused with `ERR_CARDS_028`, and the answer names this minimum. The configured floor (`lepo_topup_min`) is named only when the quote cannot be read. The app can call `GET /api/v1/cards/issued/{card}/topups/estimate` without an amount to show the minimum before the person types.

Only a completed USDC deposit is converted, and always by its full amount. A deposit in another currency stops the top-up with the reason `WRONG_CURRENCY`. A deposit that is still confirming waits.

## Withdrawals ("Send to wallet")

A withdrawal moves card money back to the user's own wallet. It runs in five steps. First the card is unloaded. Then the dollars are exchanged to USDC. Then a withdrawal request is made, and Lepo emails the user an 8-character code. The user enters the code in the app to confirm. The withdrawal is complete when our EVM mirror or Lepo sees the delivery.

The statuses are `unloading`, `converting`, `awaiting_code`, `sending` and `completed`. A withdrawal can also end as `cancelled` or `failed`. Every step is written to the append-only `card_withdrawal_events` table.

The server picks the destination address from the user's `blockchain_addresses` rows and copies it onto the withdrawal. A new address has a 24-hour cool-down. A request that sends its own address is refused with `ERR_CARDS_036`. The emailed code is never stored, logged or queued.

The `AdvanceLepoWithdrawals` job runs every minute and on the `card.unload` and `wallet.withdrawal` webhooks. It runs even while `CARD_WITHDRAWALS_ENABLED` is off. A withdrawal that has passed the unload therefore still finishes. A withdrawal that has not reached the unload is cancelled with the reason `withdrawals_disabled`. A code that nobody enters for 72 hours goes to an operator.

## One money flow per user

Top-ups, withdrawals and a card cancel take the same lock, `cards:lepo:money:{user_id}`. Only one of them can move a user's money at a time. While a top-up or a withdrawal of a user waits in `needs_attention`, the user's other money flows wait too.

## When something stops in `needs_attention`

Each money call to Lepo saves its idempotency key and its step before the call. A call is never repeated after an unclear answer, such as a timeout or a server error. The job first tries to settle the outcome by reading Lepo's records. When the reads cannot decide, the row moves to `needs_attention` with a short reason in `last_error`. An operator then checks the operation at Lepo and closes it with a command.

### Look first

```bash
php artisan cards:inspect-user user@example.com
php artisan cards:inspect-withdrawal <withdrawal-id>
```

`cards:inspect-user` prints the user's cardholder, funding account, cards, top-ups and withdrawals. `cards:inspect-withdrawal` prints one withdrawal, its audit trail and the live reads at Lepo. Pass `--no-live` to skip the reads. Neither command prints secrets.

### Close a top-up

```bash
php artisan cards:resolve-topup <topup-id> completed --credited-cents=1234 --note="Load seen at Lepo"
php artisan cards:resolve-topup <topup-id> failed --note="No conversion at Lepo"
```

Use `completed` when the money reached the card. `--credited-cents` is then required and must be the amount that reached the card. Use `failed` when it did not. `--note` is always required and says what you checked.

### Close or continue a withdrawal

```bash
php artisan cards:resolve-withdrawal <withdrawal-id> completed --received-amount=12.34 --tx-hash=0x... --note="Transfer seen on chain" --operator-email=you@example.com
php artisan cards:resolve-withdrawal <withdrawal-id> failed --money-location=card --note="Unload not done at Lepo" --operator-email=you@example.com
php artisan cards:resolve-withdrawal <withdrawal-id> resume --note="Unload done at Lepo" --operator-email=you@example.com
```

`--note` and `--operator-email` are always required.

- Use `completed` when the USDC reached the wallet. Pass `--received-amount` and `--tx-hash`.
- Use `failed` to end the withdrawal. `--money-location` says where the money is now: `card`, `usd`, `usdc` or `returned`. Use it when you follow up with the user.
- Use `resume` when the step that stopped clearly happened at Lepo. The job then continues from the next step. After an unclear unload, pass `--unloaded-cents`. After an unclear exchange, pass `--usdc-amount`. A withdrawal request that stopped without an answer is repeated once, with the same idempotency key. A request that Lepo clearly refused (`WITHDRAWAL_REFUSED`) moved no money. It is sent again with a new key, and the new key is noted in the audit trail. Fix the cause of the refusal at Lepo first.

Three reasons concern the exchanged USDC before the withdrawal request. `USDC_NOT_SETTLED` means that Lepo did not show the USDC as available within an hour of the exchange. `USDC_UNREADABLE` means that Lepo's balance could not be read for that hour. A resume gives the job a fresh hour of waiting. `USDC_SPENT_BY_EARLIER_REQUEST` means that a repeated request found less USDC than needed, so the earlier unclear request may have sent it. Check Lepo's withdrawals for that request before you close or resume it. The audit line of each of these stops shows the available and the needed USDC.

Some reasons need Lepo's answer before a resume is allowed. These are `CODE_LOCKED`, `REQUEST_EXPIRED` and `SEND_FAILED`.

Both resolve commands take the user's money lock. When another money operation is running for the user, the command refuses and asks you to try again in a minute.

## Card waitlist deposits

`cards:purge-expired-deposits` is not a Lepo command. It closes card waitlist deposit sessions at Stripe Checkout that are older than 24 hours. The scheduler runs it every day at 03:30, and `--cap` overrides the number of rows per run.

## Files referenced

- `config/cardissuance.php` holds the switches and the Lepo settings.
- `app/Domain/CardIssuance/Providers/Lepo/LepoTopUpPipeline.php` moves a deposit onto the card.
- `app/Domain/CardIssuance/Providers/Lepo/LepoWithdrawalPipeline.php` runs the withdrawal steps.
- `app/Domain/CardIssuance/Http/Controllers/LepoWebhookController.php` receives the webhooks.
- `app/Domain/CardIssuance/Console/Commands/` holds the operator commands.
