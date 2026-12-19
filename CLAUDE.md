# CLAUDE.md

## Essential Commands

```bash
# Code quality (run before commit)
./vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.php
XDEBUG_MODE=off vendor/bin/phpstan analyse --memory-limit=2G
./vendor/bin/pest --parallel --stop-on-failure

# Development
php artisan serve                    # Start server
npm run dev                          # Vite dev server
php artisan l5-swagger:generate      # API docs

# Solana operations
php artisan solana:backfill                    # Register addresses for existing users
php artisan solana:sync                          # Push addresses to Helius webhook
php artisan solana:backfill-transactions       # Fetch historical tx from Helius API

# User & Admin management
php artisan user:create --admin      # Create user (--admin for admin role)
php artisan user:promote user@email  # Promote existing user to admin
php artisan user:demote user@email   # Remove admin role
php artisan user:admins              # List all admin users
php artisan user:block user@email --reason="..." --operator-email=admin@...  # Block an account and end all its access
php artisan user:unblock user@email --operator-email=admin@...                # Lift the block

# Reviewer / demo accounts (operator-only; requires admin role)
php artisan account:provision-reviewer --email=appreview@... --operator-email=admin@...
php artisan account:list-reviewers
php artisan account:disable-reviewer --email=X --operator-email=admin@...   # or --all-expired (no operator needed)
php artisan account:purge-reviewer --email=X --operator-email=admin@... --confirm  # anonymizes email + disables

# Bridge.xyz ramp ops
php artisan bridge:inspect-user user@example.com         # print bridge_customer + va + ramp sessions
php artisan bridge:sync-dev-fee --email=user@example.com # reconcile dev_fee_bps with current tier
php artisan bridge:sync-dev-fee --all --dry-run          # batch backfill (preview mode)

# Deploy preflight (CI/CD gate)
php artisan ops:verify-env --json    # exit 1 = blocked; FAILs only block in production (or --strict)
```

## Architecture

- **Web3 Integration**: `app/Infrastructure/Web3/` (EthRpcClient, AbiEncoder) — also legacy `app/Domain/Relayer/Services/EthRpcClient.php`
- **ZK Circuits**: `storage/app/circuits/` (Circom sources + Solidity verifiers)
- **62 domains** in `app/Domain/` (DDD bounded contexts)
- **Payment Protocols**: x402 (Coinbase), MPP (Stripe/Tempo), AP2 (Google)
- **HyperSwitch** (`app/Domain/Payment/Services/HyperSwitch/`): EXPERIMENTAL but WIRED (PR #1118) — opt-in via `HYPERSWITCH_ENABLED` (off by default; Stripe is the default deposit rail). `DepositController` routes card deposits through `HyperSwitchPaymentService::startDeposit`; the webhook credits via `AccountCreditService` (amount from the stored intent, idempotent via `processed_webhook_events`, deadlock-safe — tenant-connection credit kept out of the default-connection claim txn). Intent status flows pending→processing→completed|`completion_failed` (the latter for operator reconciliation — failures are never disguised as completed). Routing-intelligence/analytics are NOT exposed yet. Webhook credit FK pitfall: `account_balances.asset_code`→`assets.code`, so MultiConnection tests must seed the asset
- **Packages**: `packages/zelta-sdk/` (Payment SDK), `packages/zelta-cli/` (CLI binary), `packages/finaegis-mcp-stdio/` (MCP stdio wrapper)
- **Event Sourcing**: Spatie v7.7+ with domain-specific tables
- **CQRS**: Command/Query Bus in `app/Infrastructure/`
- **GraphQL**: Lighthouse PHP, 45 `#import`s in `graphql/schema.graphql` (43 domain schemas + `directives` + `subscriptions`)
- **Multi-Tenancy**: Team-based isolation (`UsesTenantConnection` trait)
- **Event Streaming**: Redis Streams publisher/consumer with DLQ + backpressure
- **Hybrid encryption (experimental)**: `app/Domain/Security/Services/PostQuantum/`. `MlKemService` and `MlDsaService` are built on X25519 and Ed25519 with an extra hash-based layer. They are not standard ML-KEM-768 or ML-DSA-65 implementations and do not provide post-quantum security. Never describe them as post-quantum or quantum-safe
- **Stack**: PHP 8.4 / Laravel 12 / MySQL 8 + MariaDB 11.4 (CI) / Redis / Pest / PHPStan Level 8 (phpstan 2.3.7, larastan 3.15)

## Code Conventions

```php
<?php
declare(strict_types=1);
namespace App\Domain\Exchange\Services;
```

- Symfony Console 7.x: use constructor `parent::__construct('name')`, NOT `$defaultName` static property
- Eloquent: always set explicit `$table` when class name doesn't match (e.g. `WebSocketSubscription` → `websocket_subscriptions`)
- Import order: `App\Domain` → `App\Http` → `App\Models` → `Illuminate` → Third-party
- Commits: `feat:` / `fix:` / `test:` / `refactor:` + `Co-Authored-By: Claude <noreply@anthropic.com>`
- Tests: Always pass `['read', 'write', 'delete']` abilities to `Sanctum::actingAs()`

## CI/CD

| Issue | Fix |
|-------|-----|
| Cache counters (concurrent) | Use `Cache::add($key, 0, $ttl)` + `Cache::increment()` — never read-then-write |
| Service locator in hot paths | Inject via constructor, don't use `app()` — especially in latency-sensitive code |
| PHPStan type errors | Cast return types, add `@var` PHPDoc, null checks |
| PHPStan `->first()` nullable | Use `assert($x instanceof Model)` after expect not-null |
| PHPStan `json_encode` | Cast `(string) json_encode(...)` — returns `string\|false` |
| PHPStan `env()` in config | Cast `(string) env(...)` before `explode()` etc. |
| Unit tests use `config()` | Add `uses(Tests\TestCase::class)` — pure unit tests lack app container |
| Test scope 403s | Add abilities to `Sanctum::actingAs($user, ['read', 'write', 'delete'])` |
| Code style | `./vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.php` |
| PHPCS | `./vendor/bin/phpcbf --standard=PSR12 app/` |
| Financial arithmetic | Always use `bcmath` (`bcadd`, `bcsub`, `bcmul`, `bcdiv`) — NEVER `(float)` for money. Normalize with `bcadd($val, '0', 4)` |
| DB transactions | Wrap multi-table financial writes in `DB::transaction()` — use `lockForUpdate()` for balance checks |
| XML parsing | Always pass `LIBXML_NONET` to `SimpleXMLElement` when parsing external input (XXE prevention) |
| PHPCS version | CI runs `vendor/bin/phpcs` from `composer.lock` (v4.0.4) — run `./vendor/bin/phpcs` locally to match before pushing |
| PHPStan `numeric-string` | bcmath requires `numeric-string` type — use `bcadd($val, '0', 4)` to normalize, not `(float)` cast |
| `assert()` as auth guard | Use `if (!$user instanceof User) return 401` — `assert()` compiled out with `zend.assertions=-1` |
| MariaDB UUID columns | Must be RFC 4122 (version=4 nibble, variant=10xx bits) — raw hashes rejected |
| Webhook auth bypass | Use `app()->environment('local', 'testing')` — never `return true` for non-prod |
| Solana addresses | Case-sensitive — never `strtolower()` (unlike EVM which lowercases) |
| Helius API key | Must be query param `?api-key=` — does NOT support Authorization header |
| Webhook metadata | Whitelist fields via `array_intersect_key()` — never store raw `$tx` payload |
| Bypass flag missing test | Every new bypass flag in `account_flags` needs a matching feature test in `tests/Feature/AccountProvisioning/Bypasses/` asserting both sides (flag set = allow, flag unset = enforce) |
| Multi-connection deadlock under DB::transaction | Do not wrap flows that touch UsesTenantConnection models in `DB::transaction()` — those models run on a separate MySQL session and will self-deadlock against the wrapping connection's row locks. Add a regression test in `tests/MultiConnection/`. |
| Changing a custodial balance | Only through `LedgerPostingService` (`app/Domain/Account/Ledger/`): the account event stream (`Account\AssetTransactionAggregate`) is the truth and `account_balances` its projection. Pass a stable reference per operation (retries book once). A direct `account_balances` write fails the daily `ledger:verify-balances`; tests seed spendable money with `Tests\Support\LedgerBalances::seed()`. Runbook: `docs/operations/ledger-balances.md` |

```bash
gh pr checks <PR_NUMBER>              # Check PR status
gh run view <RUN_ID> --log-failed     # View failed logs
```

## Distribution Packages

Brand in UI stays "Zelta" — only distribution package identifiers use the `@finaegis` scope (the `@zelta` npm scope was already taken). PSR-4 namespaces (`Zelta\\`) and CLI bin name (`zelta`) are unchanged.

| Registry | Package | Tag trigger |
|---|---|---|
| npm | `@finaegis/cli` | `cli-v*` |
| npm | `@finaegis/sdk` | `js-sdk-v*` |
| npm | `@finaegis/payment-sdk` | (future) |
| npm | `@finaegis/mcp` | `mcp-v*` |
| Packagist | `finaegis/payment-sdk` | `sdk-v*` |
| Packagist | `finaegis/cli` | `cli-v*` |
| Packagist | `finaegis/php-sdk` | `php-sdk-v*` |
| PyPI | `finaegis` | `py-sdk-v*` |

The three npm release workflows (`cli-release.yml`, `sdk-javascript-release.yml`, `mcp-release.yml`) publish with npm trusted publishing (OIDC): each package has a trusted publisher on npmjs.com (GitHub Actions, owner `FinAegis`, repository `core-banking-prototype-laravel`, the workflow file name, no environment), and the job needs `id-token: write` and npm 11.5.1 or later. `NPM_TOKEN` is no longer needed once trusted publishing is set up for all three packages.

Required repo secrets for release workflows: `PYPI_TOKEN`, `PACKAGIST_USERNAME`, `PACKAGIST_TOKEN`, `MIRROR_PAT` (fine-grained PAT with Contents:write on `FinAegis/payment-sdk`, `FinAegis/cli`, `FinAegis/php-sdk`, `FinAegis/mcp`).

Packagist sources the three PHP packages from **split-mirror repos**, not the monorepo — Packagist only reads root `composer.json`. The `monorepo-split.yml` workflow auto-pushes `packages/zelta-sdk/`, `packages/zelta-cli/`, `sdks/php/`, and `packages/finaegis-mcp-stdio/` into their respective mirrors on every `main` push and release tag (via `splitsh/lite`). Mirror tags use a stripped prefix: `sdk-v1.0.1` → mirror tag `v1.0.1`.

## Admin Panel — Brand & Module Visibility

- Brand fallback in `AdminPanelProvider` is `Zelta` (production); demo deployments override with `BRAND_NAME`
- Auth pages read `config('brand.name')` — never hardcode "FinAegis" in `authentication-card-logo.blade.php` or `application-logo.blade.php`
- Footer "open-source" tagline only renders in demo mode or when `SHOW_PROMO_PAGES=true`
- Non-admin users hitting `/admin` redirect to `/dashboard` with a flash error via `App\Filament\Http\Middleware\RedirectNonAdmins` (replaces Filament's bundled `Authenticate` so non-admins don't get a bare 403)
- Resources gate by nav group via `App\Filament\Admin\Traits\RespectsModuleVisibility` (already on every Resource)
- Widgets gate by `$adminModule` (matching a nav group) via `App\Filament\Admin\Traits\WidgetRespectsModuleVisibility` — set on every widget under `app/Filament/Admin/Widgets/`. Widgets with their own `canView()` AND the module check via `static::adminModuleAllowsView()`
- Production envs default `SHOW_PROMO_PAGES=false`; Zelta also pins `ADMIN_MODULES` to the mobile-wallet scope in `.env.zelta.example`
- `ADMIN_HIDDEN_ITEMS` (class names, e.g. `RewardQuestResource,PluginMarketplace`) hides single menu items inside visible groups; admin pages under `app/Filament/Admin/Pages/` use `RespectsModuleVisibility` too

## MCP Server (v7.11.0+)

- Public endpoint: `https://mcp.zelta.app/mcp` (subdomain handled in `bootstrap/app.php`)
- Subdomain routes: `app/Domain/MCP/Routes/api.php` — minimal middleware (no CSRF, no Sanctum, no web session)
- Tool catalog: `config/mcp.php` (`tools` key) — kill-switches per tool via `MCP_TOOL_*` env vars
- OAuth AS: Laravel Passport (existing) extended with DCR at `/oauth/register`
- Spec: `docs/superpowers/specs/2026-04-27-mcp-server-design.md`
- npm wrapper: `packages/finaegis-mcp-stdio/` published as `@finaegis/mcp`, mirrored to `FinAegis/mcp` on `mcp-v*` tags
- Public-directory submissions: `packages/finaegis-mcp-stdio/server.json` (Official MCP Registry, namespace `app.zelta/mcp`) + `smithery.yaml`. Runbook: `docs/operations/mcp-directory-submissions.md` — DNS verification, publish CLI, Connectors form values, status tracking

| Pitfall | Fix |
|---|---|
| Scope names use snake_case + `:` separator (`accounts:read`, `payments:write`) | Match exactly — Passport's `Scope::can()` is case-sensitive |
| Subdomain not resolving | Verify Cloudflare CNAME for `mcp.*` and the bootstrap branch ordering (mcp before protocol subdomains) |
| 401 with no `WWW-Authenticate: Bearer resource_metadata=...` | `McpOAuthGuard` not applied — check route middleware list |
| `Auth::user()` returns null inside a tool under MCP | Guard must call `Auth::shouldUse('api')` after token resolution; existing tools call `Auth::user()` against the default guard |
| `http://localhost` rejected at DCR | Use `127.0.0.1` (RFC 8252 §7.3) — our validator is strict on the literal IP |
| Float-money in catalog amounts | Saga converts major→minor via `bcmath`; never `(int)($amount * 100)` |
| Stale tool count in dev portal | `developers/mcp-tools.blade.php` — keep in sync with `config('mcp.tools')` count |
| Connectors Directory rejects "missing tool annotations" | Every catalog entry needs a `title`; `tools/list` derives `readOnlyHint`/`destructiveHint`/`idempotentHint` from `is_write` automatically (`JsonRpcRouter::handleToolsList`) |
| `Call to undefined method User::token()` on POST /mcp | `User` uses Sanctum's `HasApiTokens`, and Passport 13's guard attaches an `AccessToken` through `withAccessToken()`. Read it with `currentAccessToken()` and load the stored `Token` by `oauth_access_token_id` (`McpOAuthGuard::storedToken`). `is_callable([$user, 'token'])` is always true through Eloquent's `__call` |
| Web page 500 on api./mcp./x402./mpp. subdomains | Those hosts load API routes only, but packages register web pages (Fortify `/login`). `RefuseWebPagesOnServiceSubdomains` answers 404 for the whole `web` group there; the L5-Swagger pages are registered only in `routes/web.php` |

## Wallet Send (v7.12.0+)

Non-custodial flow. Privy holds the keys (passkey-controlled smart accounts on EVM, device-bound ed25519 on Solana); the device signs every transaction. Backend never sees private key material.

- Auth bridge: `POST /api/v1/auth/privy-login` — JWT verified via JWKS (firebase/php-jwt), exchanged for a Sanctum token
- Account resolution (mobile and web): `App\Domain\Auth\Services\PrivyAccountLinker`. Lookup by `privy_user_id`, then an existing account with the same email (case-insensitive) is linked, then a new account is created under the registration switch. An account without `privy_user_id` is linked, not refused; if its `email_verified_at` was null (possible pre-account hijack), the link replaces the password, clears 2FA and the social link, and ends tokens, OAuth grants, sessions, remember-me, mobile devices and API keys. 409 `EMAIL_ALREADY_EXISTS` (web: flash refusal) remains only when that account is linked to a different Privy identity, or has confirmed two-factor authentication (never auto-linked; audit row `auth.privy_link_refused_two_factor`). Linking skips the registration gate and writes an `auth.privy_identity_linked` audit row
- Web `/login` Privy email-OTP (gated by `MCP_WEB_PRIVY_LOGIN=true`): server-side REST proxy to `POST /api/v1/passwordless/{init,authenticate}` on `auth.privy.io`. Issues a Laravel session via `Auth::login()` and redirects to `intended()`. Replaces legacy Jetstream email+password when the flag is on. Same `User` table and the same `PrivyAccountLinker` lookup as mobile, so cross-client account merging Just Works. See `app/Http/Controllers/Web/PrivyWebAuthController.php`
- Address registration: `POST /api/v1/wallet/addresses` takes the Privy embedded EVM signer and the Solana ed25519 key. EVM money lives in the SimpleAccount v0.6 the signer owns (`SimpleAccountV06`, factory `0x9406…6454`, same address on polygon/base/arbitrum/ethereum, computed offline exactly like the factory's `getAddress(owner, 0)`): stored as the active row (`privy_smart_account`, metadata `owner_address`), the signer as an inactive `privy_embedded_signer` row. Sends build v0.6 UserOperations from the smart account (init code until deployed, nonce from the EntryPoint); the device signs the userOpHash with personal_sign (EIP-191, 65 bytes). `wallet:adopt-smart-accounts` (dry run unless `--apply`) moves users whose signer was stored as the smart account
- Send: `POST /api/v1/wallet/transactions/prepare` returns unsigned payload, `POST /api/v1/wallet/transactions/submit` accepts the signed blob
- Conversions: `GET /api/v1/wallet/conversions` and `POST /api/v1/wallet/conversions/prepare` (`PusdConversion`) turn Polymarket USD (pUSD) into USDC with one server-built SimpleAccount `executeBatch` (offramp unwrap to USDC.e, Uniswap 0.01% swap, 0.5% floor, refused below 99% of par); pUSD on the signer is pulled in with an EIP-2612 permit. Submit and by-intent are the send ones; the record's metadata kind is `conversion`. `EvmUserOpPreparer::prepareCall()` sponsors server-built calldata only
- Sponsored-send guardrail: EVM gas is Pimlico-sponsored, so sends cost the platform money. `config/wallet.php` `sponsorship` caps per-user (30/day) + global (5000/day) sends — cache counters, reset 00:00 UTC, return HTTP 429 (`SEND_DAILY_LIMIT_REACHED` / `SEND_TEMPORARILY_UNAVAILABLE`). Ethereum L1 sends are disabled — `WALLET_SEND_EVM_NETWORKS` defaults to `polygon,base,arbitrum` (L1 gas is uncapped); a disabled network returns 422 `NETWORK_DISABLED`
- Wire contract: prepare/submit accept snake_case (canonical: `quote_id`, `intent_id`) and still accept legacy camelCase (`quoteId`, `intentId`). `evm.ownerPasskeyCredentialId` stays camelCase. `Idempotency-Key` is an HTTP header, not a body field.
- Solana fee-payer sponsorship: a non-custodial wallet holds SPL tokens but no SOL, so it cannot pay its own tx fee. When `WALLET_SOLANA_SPONSOR_SECRET_KEY` is set (base58 64-byte ed25519 secret) the sponsor account becomes the fee payer (account index 0) and `SolanaSendSubmitter` co-signs server-side; the device still signs the same opaque message bytes (mobile contract unchanged). Two-signer message — signatures ordered `[sponsor, sender]`. Unset = legacy single-signer (sender pays, fails for a 0-SOL wallet). `solana:check-sponsor-balance` runs hourly and alerts (CRITICAL + non-zero exit) when the sponsor SOL balance drops below `WALLET_SOLANA_SPONSOR_LOW_BALANCE_LAMPORTS`
- Confirmation: `HeliusTransactionProcessor` for Solana (existing webhook), `PollEvmWalletSendConfirmations` for EVM (cron, every minute)
- Operator commands: `php artisan privy:verify-jwt <token>`, `php artisan wallet:inspect-user <email>`
- Spec: not in the repo; see PR #1017

| Pitfall | Fix |
|---|---|
| `GuzzleHttp\ClientInterface` unbound | Bind to `Client::class` in `AppServiceProvider::register` — without it, `PrivyJwtVerifier` fails to resolve and `/privy-login` 500s |
| EVM address case | Always `strtolower()` for storage (matches our existing EVM convention) — Solana stays case-sensitive |
| Float-money amounts | Preparers validate `amount` against numeric-string + bcmath; never `(float)` for money |
| Idempotency key on the wrong field | It's an HTTP header (`Idempotency-Key`), not a body field — matches `/pay`/`/pay/card` |
| `quote_id` vs `quoteId` | prepare/submit normalise both spellings (`$request->merge` before `validate`) — snake_case is canonical, camelCase kept for older builds. Validation errors are keyed `quote_id`/`intent_id` |
| Adding a new send/receive asset | Add the case to `App\Domain\MobilePayment\Enums\PaymentAsset` (decimals + label) AND make sure `EvmTokens` / `SolanaTokens` have the contract / mint. The receive QR builder uses `SolanaTokens::mintFor()` per Solana Pay spec — `spl-token` must be the mint, not the symbol. v7.13.1 added USDT this way |
| Network casing on quote vs prepare | Both endpoints validate against `PaymentNetwork::values()` — case-sensitive: `SOLANA`/`TRON` uppercase, `polygon`/`base`/`arbitrum`/`ethereum` lowercase. Pre-existing enum inconsistency; quote response is `{ success, data: { quote_id, network, ... } }` (snake_case keys inside `data`). Request bodies on prepare/submit accept snake_case (canonical) or camelCase for the id field, but the `network` value itself is not normalised — mobile must send the exact enum value |
| Send reported failed while it landed | A broadcast that times out or gets a 5xx may still be accepted. It stays `submitted` with `metadata.submit_outcome = unknown` (`RpcOutcomeUnknownException`, `SolanaRpcException::isOutcomeUnknown()`). EVM fails it (`BUNDLER_NOT_ACCEPTED`) only after the paymaster sponsorship expired (Pimlico default 10 min, `PimlicoPaymasterService::SPONSORSHIP_VALID_SECONDS`) and the EntryPoint nonce shows it never ran; Solana drops it only past `last_valid_block_height`. Pimlico's `eth_getUserOperationByHash`/receipt see mined operations only, so they prove nothing about queued ones |
| First EVM send fails with `AA20 account not deployed` | `EvmUserOpPreparer` must get `SimpleAccountV06` and `UserOpGasPrice`; it is bound in `WalletServiceProvider`. The container leaves nullable `= null` constructor services null, so never rely on autowiring for them, and test the binding through `app()` |
| Alchemy deliveries refused, or `CAPPED_CAPACITY` | Webhooks made in the Alchemy dashboard need their signing key in `webhook_endpoints`. Never watch a token contract (USDC, USDT): it sends every transfer of the token |
| Pimlico down or refusing | Alchemy is the fallback when `WALLET_EVM_USEROP_PROVIDERS=pimlico,alchemy` and `ALCHEMY_GAS_POLICY_ID` plus its key are set (`UserOpProviders`). Prepare tries them in order (nothing is broadcast there); one that cannot be reached is skipped for 5 minutes. The send keeps `metadata.userop_provider`, and submit and the confirmation poller use only that provider, because its paymaster signed the operation and its fees. The Alchemy policy's sponsorship expiry must not exceed `ALCHEMY_GAS_SPONSORSHIP_VALID_SECONDS` (the poller fails an unknown-outcome send after it). Either order works (`alchemy,pimlico` makes Alchemy first). Reads go to a second node per network (`*_RPC_FALLBACK_URL`) when `*_RPC_URL` gives no answer; writes never do. `ALCHEMY_GAS_SPONSORSHIP=bundler` (v7.19.23) uses Alchemy's Bundler Sponsored Operations instead of its paymaster: zero fees, no `paymasterAndData`, header `x-alchemy-policy-id` on the estimate and the send, policy of the Gas Sponsorship type; Alchemy checks the policy only at the send, so a refusal there fails that send and moves the next sends to the next provider. Check with `php artisan wallet:check-userop-providers` (read-only) |
| Concurrent submit of one intent | Submit holds a per-intent cache lock; a second submit gets 409 `SUBMIT_IN_PROGRESS` instead of broadcasting again |
| Solana fee payer drained through receiver accounts | Opening a receiver's token account costs the sponsor rent, and the receiver gets it back by closing the account (scripted accounts did this 537 times in December 2026). The preparer opens one only for a send of at least `WALLET_SOLANA_NEW_RECEIVER_MIN_AMOUNT` (1), from an account older than `WALLET_SOLANA_NEW_RECEIVER_TRUSTED_AFTER_DAYS` (7) or with that much in Solana deposits (an EVM token can be named USDC by anyone), never again once a confirmed or submitted send reached it, and within the daily caps (`NewReceiverAllowance`: 1 per user, taken at prepare once per receiver; 10 overall, taken at broadcast and given back when the network refuses the send). Refusals are 422 `NEW_RECEIVER_MIN_AMOUNT`, `RECEIVER_ACCOUNT_CLOSED` or `NEW_RECEIVER_NEEDS_DEPOSIT`. Any send below `WALLET_SEND_MIN_AMOUNT` (0.01) is 422 `SEND_AMOUNT_TOO_SMALL`; `error.meta.min_amount` names the minimum |

## SEPA through CENTROlink (FinAegis, off by default)

SEPA credit transfers and SEPA instant payments for FinAegis accounts. Domain: `app/Domain/Sepa/`. Spec: `docs/superpowers/specs/2026-12-10-sepa-centrolink-connector-design.md`. It works only against the built-in CENTROlink simulator (`SEPA_TRANSPORT=simulator`, never in production); the real connection (`CentrolinkTransport`) is not built.

- Switches: `SEPA_ENABLED`, `SEPA_TRANSPORT`, `SEPA_PARTICIPANT_BIC`, `SEPA_BANK_CODE` (five digits of our IBANs), `SEPA_INSTANT_MAX_AMOUNT` (own cap; empty = none, a value that is not an amount refuses all instant payments).
- API: `GET /api/v1/sepa/account`, `GET|POST /api/v1/sepa/payments` (`scheme` `sct` or `sct_inst`, `Idempotency-Key` header), `GET /api/v1/sepa/payments/{id}`. The app gets `sepa.payment.updated` on `private-user.{id}`.
- States: pending → submitted → settled → returned; an ordinary payment to a listed name is held (debited, not sent) → pending (released, then sent as usual) | rejected; pending/submitted/unknown → rejected; an instant payment without an answer after 10 s plus 5 s grace becomes `unknown` and a pacs.028 is sent (`sepa:instant-deadlines`, every minute). Incoming: received → credited → returned (accepted recall), or rejected.
- Reconciliation: each camt.053 goes to `SepaReconciliationService` (one row per statement message id, so a repeat changes nothing); differences open `statement_*` cases. A matched entry settles an `unknown` instant payment and stamps `metadata.settled_by_statement`. Simulator statement: `sepa:simulator-statement` at 00:15 UTC.
- Payee name check and screening: `POST /api/v1/sepa/payee-checks`; a send whose check is not `match` needs `payee_check_accepted`, else 422 `ERR_SEPA_009`. Screening (`ScreeningGate`, budget `sepa.screening.budget_ms`) checks the other party of every ordinary payment in and out. It does not check the payer or payee of an instant payment, which Article 5d(2) of Regulation (EU) No 260/2012 forbids. An ordinary outgoing hit is debited and `held`, with a `screening_hit` case; `sepa:decide {payment} sent` clears the payee and sends it, only while the payer is clear, and `rejected` refuses it (LEGL) and refunds it. Its case cannot be closed by hand while it is held. The stuck-pending wait counts from a payment's last change. An incoming hit is frozen, never sent back (EU sanctions rules forbid making money available to a listed person): we answer ACSC, the payment becomes `frozen` with no ledger posting, the case has `action: frozen`, a recall of it is refused (LEGL), and only `sepa:decide {payment} credited` releases it to the customer (that also closes the case); an instant hit whose answer may not have arrived stays `received`, and the operator can only freeze or reject it, never credit it; the hit is stored in `metadata.sanctions_hit` and the case opened before any answer leaves, a repeat delivery is never screened again, the case cannot be resolved by hand while the money is held, and frozen money with no euro account offers no outcome (it waits for the authority); a payment we cannot read (not euro, no amount) is still rejected; reconciliation counts the freeze as money in and the release not again, no answer refuses with `ERR_SEPA_011` (incoming: MS03). Providers `SEPA_VOP_PROVIDER` (only `simulated`) and `SEPA_SCREENING_PROVIDER` (`simulated` or `eu`; `ops:verify-env` fails `simulated` in production).
- Finventi payee check (`SEPA_VOP_PROVIDER=finventi`): `FinventiVopClient` calls Finventi's separate payee check service (`sepa.finventi.vop`: own host, own client `api-vop-client`, snake_case fields), never the payment gateway. `SEPA_FINVENTI_VOP_DIRECTORY` sends our IBANs and holder names to Finventi's list every 15 minutes (`sepa:finventi-vop-directory`, `sepa_finventi_vop_entries` keeps only an HMAC of the name); a customer whose email ends in `@anonymized.local` (GDPR erasure) is taken off, never sent with the made-up name, and so is the sign-up placeholder `PrivyAccountLinker::PLACEHOLDER_NAME` ("New User"). A row is `pending` before each add or update call, so a lost answer is resent or removed by the next run.
- EU sanctions list (`SEPA_SCREENING_PROVIDER=eu`, spec `docs/superpowers/specs/2026-12-11-sepa-eu-sanctions-list-design.md`): `sepa:sanctions-import` (every hour; the first failed import pages `SepaOnCall` once, and again when the list is older than `max_age_hours` = 25; `--file=` for a downloaded copy) streams the European Commission's Financial Sanctions Files XML 1.1 into `sepa_sanctions_lists` / `sepa_sanctions_names`. The whole file is read before anything is written; fewer than `min_entities` (1000) subjects or a broken file never replace the active list; the same `globalFileId` only moves `checked_at`. `EuSanctionsScreening` answers `unavailable` with no list, a list not checked for 48 hours, or a name without letters. Matching (`SanctionsNameMatcher`, owner's rule: a similar name is a hit). Names are transliterated the Russian way (`Str::ascii(..., 'ru')`: Mishustin, Prigozhin), apostrophes removed, legal forms and titles dropped. Words count as alike when equal, or 5+ letters and one letter apart (two for 8+ letters). A hit is: the same words in any order; every word of a strong listed name inside the subject; for persons only, every subject word inside a strong listed name together with its first and last word (a name without the patronymic); or 85% alike overall. One-letter words and repeated words do not count; weak names hit only on the same words. `EuSanctionsScreening` caches the rows and a word index per list and checks only names that share a word close to the subject's (real list: 47 ms on average, 259 ms at most, 529 ms for the first check after an import). Measured against the real list on 2026-12-11: 0 of 288 common Lithuanian and Polish names hit, 1 to 5 of about 140 English, German, Southern European and East Asian names, 109 of 306 common Russian names and 60 of 204 Arabic and Turkish names, mostly real listed names. Exact one-word names such as ESO, AMD and HM hit. A strong listed company whose name without legal-form words is one word of 7+ letters, not in `COMMON_COMPANY_WORDS`, also hits inside a longer payee name (Sberbank of Russia). A failed import and an unavailable screening log critical (the latter once an hour).
- Customer screening (Article 5d(1), spec `docs/superpowers/specs/2026-12-12-sepa-customer-screening-design.md`): `CustomerScreening` checks every user with a SEPA IBAN (`sepa:screen-customers`, daily at 02:30 and after every changed EU list). It checks the name and `user_profiles.date_of_birth`, and a listed person whose birth dates (`sepa_sanctions_names.birth_dates`) all differ is not a hit. One row per user is kept in `sepa_customer_screenings`. A result older than 24 hours or from another list is checked again on the customer's next payment. A listed customer is blocked: sending gives `ERR_SEPA_014`, and incoming money (instant too) is frozen. A new hit opens a `customer_screening_hit` case. `sepa:customer-hit {user uuid} cleared|confirmed --note= --operator-email=` decides it: cleared stores an allow-list entry, and confirmed keeps the customer blocked whatever later checks say. "unavailable" never clears a customer and never replaces a hit. A hit whose case is still open stays a hit, even after the customer renames themselves. An EU list older than `sepa.screening.eu.max_age_hours` makes every stored result stale, so customers get unavailable (`ERR_SEPA_011`, incoming MS03). A birth date in another calendar rules nobody out.
- Allow-list (`sepa_screening_clearances`, `ScreeningClearances`): an operator's cleared match covers one subject and one list entry. A customer is keyed by id, name and birth date, and another party by IBAN and name. A list entry is `eu:{logicalId}` or `simulated:{name}`. Providers skip cleared keys (`ScreeningSubject::$clearedKeys`), so another list entry, or a changed name, hits again. Each clearance keeps the fingerprint of the entry version that hit (`ListEntryFingerprints`: normalised names with their strong flag, birth dates, reference, `sepa_sanctions_names.amended_on`), kept with the hit in `screening_hit.fingerprint` or `sepa_customer_screenings.entity_fingerprint`. A list without amendment dates gives no fingerprints and is imported again even with the same file id. `ClearanceReview` (daily `sepa:review-clearances`, and after every changed list) suspends it when the fingerprint changes or `review_due_at` passes (`SEPA_CLEARANCE_REVIEW_MONTHS`, default 12), opens a `clearance_suspended` case (and `clearance_review_due` 30 days before) and screens the customer again. A suspended clearance counts as none. Renewal is `SepaApprovals::RENEW_CLEARANCE` (`sepa:renew-clearance` or the case's Renew button), refused when the entry changed after the request.
- Customer texts and check deadlines (legal review points S1 and S2): while a check is open, no customer text names sanctions (page, reason texts `RR04`/`LEGL`, API docs, the email). `SepaFreezeDecisions::confirm` (admin "Confirm the freeze", `sepa:confirm-freeze --notice=` required; admin with the compliance officer role only; refused while a release approval is open) keeps frozen incoming money frozen, closes its `screening_hit` case and records `metadata.freeze_decision.notice` (`sanctions` names the law and the Financial Crime Investigation Service authorisation, `legal_reasons` says nothing more). `HeldPaymentDeadlines` (in `sepa:scan-exceptions`) counts TARGET working days from the case opening: a note after `SEPA_CHECK_ESCALATE_WORKING_DAYS` (1), a critical log and one `SepaCheckTakingLonger` email after `SEPA_CHECK_ALERT_WORKING_DAYS` (3), never to a blocked or confirmed customer.
- Sanctions report tasks (legal review points M4 and S7): `SanctionsReports::run` in `sepa:scan-exceptions` opens one `sepa_sanctions_reports` row per `screening_hit` or `customer_screening_hit` case (started at the case's opening), due at the end of the second Lithuanian working day after that day (`LithuanianCalendar`, Vilnius time; a payment for an already confirmed customer is `frozen_account_credit`, one day). It escalates once at 09:00 on the working day before the due day and once when overdue. It closes by itself only on positive evidence (`SEPA_REPORT_CLOSE_WHEN_CLEARED`): an operator's release audit row for the payment, or a customer clearance that was never confirmed; a frozen-customer credit, a task without a payment, or a frozen customer never close by themselves. Pages wait on the task (`page_pending`) until `SepaOnCall` (critical log plus `SEPA_ON_CALL_EMAIL`, no personal data) sends them, and more than three in one scan become one page. Only an admin with the compliance officer role records (`sepa:report sent`, the authority's reference), closes with a reason, or builds the evidence pack (`SanctionsReportPack`, audit row each time)
- Releasing confirmed frozen money (legal review point M4): a payment with `metadata.freeze_decision` is credited only with the number of the authorisation from the Financial Crime Investigation Service. `SepaFreezeDecisions::releaseAuthorisation()` is checked inside `SepaOperatorActions::decide` and `FinventiReceivedCredits::release`; with the second approval on, the number is stored on the request (`context.authorisation`) and read from there at approval, so a request without it fails. The payment keeps `metadata.release_authorisation`, the audit row keeps `authorisation`. Frozen money is still never sent back.
- Designations entered by hand (legal review point M6): `ManualDesignations` (`sepa_sanctions_designations`, never deleted) holds entries from the Official Journal; `ManualDesignationScreening` wraps every screening provider in `SepaServiceProvider` and checks them before the provider, so they hit even while the EU list is stale (entity key `manual:<uuid>`). Any admin enters one (panel "SEPA sanctions entered by hand" or `sepa:designation add`, which screens every customer before returning). `sepa:screen-customers --new-designations` runs every minute and screens every customer once per entry with `customers_checked_at` null; never use a queued job for that (retry_after 90 s hands a long run to a second worker). Only a compliance officer retires one, in the panel. `CustomerScreening::listRef()` appends the designations' version, so a change makes stored customer results stale.
- Web wallet (demo): `/wallet/sepa` shows the IBAN and the last payments, `/wallet/sepa/send` checks the payee name (`/wallet/sepa/check`) and sends with a hidden idempotency key, `/wallet/sepa/payments/{uuid}` refreshes every 5 seconds until the payment is final, and `/wallet/sepa/other-bank` (simulator only, 404 otherwise) pays the visitor's own IBAN from `SEPA_SIMULATOR_COUNTERPARTY_IBAN`, at most `SEPA_SIMULATOR_PAY_IN_MAX_AMOUNT` (1000.00), 5 a minute and 20 a day per person. While SEPA is on, the older bank withdrawal form sends euro to the SEPA page.
- Payment rails router: while SEPA is on, `SEPA`/`SEPA_INSTANT` go through `SepaPaymentService` and need `account_uuid` plus `Idempotency-Key` (`ERR_SEPA_012`), a name of up to 70 characters and a valid BIC (`ERR_SEPA_013`); the status lookup also finds SEPA payments by uuid.
- Operator decisions (`sepa:decide`, admin Decide): a pending, submitted or received payment is offered only after `stuck_pending_minutes` or with an open case, because a worker may still be sending it. A received payment whose credit is booked can only be credited.
- Second approval (`SepaApprovals`, `sepa_approvals`, switch `SEPA_FOUR_EYES_REQUIRED`, default on, legal review point M8): releasing frozen money, sending a held payment, clearing a customer hit and renewing a clearance only create a request, from admin Decide, `sepa:decide`, `sepa:finventi-rail-action release` or `decide-held --outcome=sent`, `sepa:customer-hit cleared`, and the case's Renew clearance button or `sepa:renew-clearance`. A command line request names its requester only by `--operator-email`, so that administrator confirms it in the panel first. Another administrator who also holds `compliance_officer` (`user:promote --role=compliance_officer`), and who did not invite the requester or get invited by them, approves it under Banking → SEPA approvals, and only then it runs, with the approver as the operator. A customer-hit request keeps its list entry and is refused if the hit changed or was confirmed since. An approval that stopped halfway can be closed as unfinished after 15 minutes. The guarded service methods refuse without a running approval, so a new entry point must go through `SepaApprovals::request()`. Freezing, rejecting and confirming a hit stay one-person decisions. Tests switch it off in `tests/TestCase.php`; `SepaFourEyesTest` turns it on.
- A statement check that stops halfway leaves its row `processing`; `sepa:scan-exceptions` turns it into `incomplete` with a `statement_incomplete` case after 10 minutes, because a redelivery of the same statement is ignored.
- Event stream: each payment has its own Spatie stream (`sepa_events`, `SepaPaymentAggregate`); `sepa_payments` is its read model. Create rows only with `SepaPayment::open()` and change state only with `moveTo()`, which writes the row and the event in one transaction.
- Operator commands: `sepa:exceptions`, `sepa:resolve-exception {case} --note= --operator-email=`, `sepa:recall {payment} --reason= --operator-email=`, `sepa:answer-recall {case} accept|refuse --operator-email=`, `sepa:decide {payment} settled|rejected|credited --note= --operator-email=`, `sepa:resend-answer {case} --operator-email=`. Admin panel: Banking → SEPA payments and SEPA cases (hidden while SEPA is off). `sepa:scan-exceptions` runs every five minutes. Simulator: `sepa:simulator-cycle` every minute; creditor names `REJECT XXXX`, `TIMEOUT`, `RETURN XXXX` and `REFUSE RECALL ...` drive its answers in tests and the demo.

| Pitfall | Fix |
|---|---|
| Booking a refund twice | An outgoing payment has one refund reference, `sepa:out:{uuid}:refund`, for a rejection, a return and an accepted recall alike, and it is booked only when the debit `sepa:out:{uuid}` exists |
| Showing an instant payment as failed on a timeout | It stays `unknown` until the status inquiry, a late pacs.002 or a return decides (an anti-goal of the spec) |
| Returning money on a recall automatically | A recall of a credited payment always waits for the operator; accepting debits `sepa:in:{msg}:{e2e}:return` once, and a spent balance keeps the case open with a note |
| Closing a recall case without answering it | `sepa:resolve-exception` refuses `recall_received`; only `sepa:answer-recall` closes it, and once the `:return` debit exists only an acceptance can finish it |
| Matching a statement entry on a real connection | `SepaReconciliationService` matches by direction and end-to-end id only. That is enough for the simulator, but real incoming payments often carry `NOTPROVIDED`. Match by message id or UETR before the CENTROlink transport goes live |
| Crediting an incoming instant payment first | For SCT Inst our positive pacs.002 goes out first and the credit follows; an answer that was not sent rejects the payment, an unclear one leaves it received and uncredited with an `answer_not_sent` case |

## Card Issuing — Lepo Finance (v7.18.0+)

Virtual consumer cards. Lepo Finance is the first provider (issuer Interlace, identity checks by SumSub); FinCard moves onto the same layer later. Domain: `app/Domain/CardIssuance/` (Lepo code in `Providers/Lepo/`). API: `/api/v1/cards/onboarding`, `/api/v1/cards/issued`, `/api/v1/cards/issued/{id}/topups`, `/api/v1/cards/issued/{id}/withdrawals` (estimate, start, `{w}/confirm`, `{w}/resend-code`), `GET /api/v1/cards/issued/{id}/3ds/code`; Lepo webhooks at `POST /api/v1/webhooks/lepo`. The partner documentation and keys live outside the repo — never commit them.

- Switches: `CARD_PROVIDERS_ENABLED` (empty = cards off), `CARD_PROVIDER_LEPO_PILOT_ONLY` + `CARD_PROVIDER_LEPO_PILOT_USERS`, `CARD_TOPUPS_ENABLED` (off until Lepo confirms the money path), `CARD_WITHDRAWALS_ENABLED` (off; also needs `LEPO_WITHDRAWAL_CHAIN_CODES` from the read-only pilot probe), `CARD_LEPO_KYC_PAGE` (`ours` = our page with the SumSub web SDK, which needs zelta.app on Lepo's SumSub allow list; `lepo` = Lepo's own hosted page from `sumsub/kyc-url`, any domain, status by webhook; while the step is kyc, GET onboarding also reads it from Lepo at most once every 30 seconds per cardholder, and a pending answer is not taken as a submission). Do not set `CARD_ISSUER=lepo`; that switch belongs to the older JIT issuers.
- Pilot users: while `CARD_PROVIDER_LEPO_PILOT_ONLY=true`, add or remove them in the admin panel (System → Users → Enable cards / Disable cards) or with `php artisan cards:pilot list|add|remove|import-env` (`--operator-email=` an admin). They are kept in `user_feature_grants` (feature `cards`) with an audit row per change, so no .env edit or restart is needed. `CARD_PROVIDER_LEPO_PILOT_USERS` is still honoured; a user listed there stays in after a revoke until removed there.
- Operator commands: `php artisan cards:inspect-user {email}`, `php artisan cards:resolve-topup {topup} {outcome} --credited-cents= --note=` (after checking the top-up at Lepo), `php artisan cards:inspect-withdrawal {id}`, `php artisan cards:resolve-withdrawal {id} completed|failed|resume --note= --operator-email=`.
- Card products (several cards per user): onboarding returns `card_products` (default first, also as `card_product`) and `can_add_card`; `POST /cards/issued` takes an optional `product_id` (unknown: 422 `ERR_CARDS_048`), stored on `cards.product_id` (null = default) and used by `open()` for the card type. Product 1 is `LEPO_CARD_PRODUCT_*` + `LEPO_CARD_TYPE_ID_VIRTUAL`; product 2 is `LEPO_CARD_PRODUCT_2_*` (offered only with id, name and type id). Card type ids never reach the app. `CARD_LEPO_MAX_CARDS` caps cards held. A top-up loads only its own card (frozen by the owner: waits); another card only when its own is closed and exactly one other can take money, else `needs_attention` `CARD_NOT_CHOSEN`. A deposit without a top-up goes to the user's first usable card.
- Card transactions: the `card.transaction` webhook (a payment, its fee, a decline, a reversal) reads the card balance again and sends `card.transaction.updated` on the user channel, in the same shape as the transaction list (`LepoCardTransactionParser`). Lepo mixes field types (`type` a string or a number, `transactionAmount` a number or a string, a merchant country of two or three letters); a fee or a reversal names its payment in `relatedCardTransactionId` (our `related_id`). A failed payment carries `decline_code` (from Lepo's free-text remark; the app words it) and `decline_reason` (Lepo's text, for support only, never shown).
- Card pushes (`CardPushNotifications`, owner decision 2026-12-02): a completed top-up, a failed or expired top-up, and a declined card payment each send one phone notification per top-up or transaction id. The data carries only our ids, the status and `decline_code`; never card numbers, the provider's name or its remark.
- Top-ups: `AdvanceLepoTopUps` runs every minute (and on deposit webhooks) under the per-user money lock `cards:lepo:money:{user_id}`; it returns at once while the switch is off. It and `AdvanceLepoWithdrawals` move no money for a blocked account (`user:block`, or a customer frozen for sanctions by `SanctionsFreeze`).
- Withdrawals ("Send to wallet", `card_withdrawals` + append-only `card_withdrawal_events`): unload → exchange to USDC → withdrawal request (emailed 8-character code) → confirm in the user's request → delivery seen by our EVM mirror or Lepo. `AdvanceLepoWithdrawals` runs every minute (and on `card.unload` / `wallet.withdrawal` webhooks) even while the switch is off, so rows past the unload finish; a row that has not reached the unload is cancelled (`withdrawals_disabled`) while it is off. One money flow per user: top-ups and withdrawals block each other under the same money lock.

| Pitfall | Fix |
|---|---|
| Retrying a Lepo money call | `crypto-to-quantum-transfer` and `cards/topup` send an `Idempotency-Key` (one UUID per operation, saved on `card_topups.conversion_idempotency_key` / `load_idempotency_key` before the call; a repeat for the same top-up reuses it). The header is best effort only (not confirmed as honoured on these two endpoints): still record the step before the call, never retry after an unclear answer, and send it to `needs_attention` for an operator to reconcile |
| Crediting a deposit | Only a completed, positive, non-dust (`LepoDepositMatcher::DUST`) USDC deposit row is converted, by its full amount (fees are listed apart, nothing subtracted). Another currency goes to `needs_attention` `WRONG_CURRENCY`; still-confirming rows wait (Polygon about 25 minutes, so top-ups wait at least 60 minutes, and an hour from the reported tx hash) |
| Card fees | `cardissuance.issuers.lepo.fees` (`LEPO_CARD_*`): issuance 100 cents, monthly 100 cents, load fee fraction 0.015. Onboarding returns `card_fees` (null when not configured); the estimate's `min_amount` keeps 5 USD on the card after all fees (first top-up also the issuance and first monthly fee) |
| SumSub web SDK fed the `sumsub/kyc-url` accessToken | That accessToken is a link to Lepo's own hosted page, not an SDK token (Lepo, 2026-11-23). Our page at `/cards/kyc/{cardholder}` (signed, path-only link) gets its SDK token from `POST /users/{id}/kyc/sumsub-access-token`, with the five questionnaire answers on every call. After approval both answer 400 `KYC_ALREADY_APPROVED`: sync the status, never show an error |
| Card number or CVV in our systems | Never. Lepo's `GET /cards/{id}/widget` (`LepoClient`) returns a short-lived `widgetToken` for Interlace Widget.js on the partner-hosted page |
| Card details page shows no number | Widget.js sends the page host to Interlace, and on zelta.app it got no card data (2026-12-03 and 12-04). The details page frames Lepo's own card page (`widgetUrl` from the same answer, host allow-listed by `LEPO_WIDGET_PAGE_HOSTS` in the server `.env`) with `parentOrigin`, and relays its `card-secure-widget-status` message only from that origin. Widget.js on our page is the fallback when `widgetUrl` is missing. Lepo allows one widget request per card per 15 seconds (else 429), so the answer is kept encrypted in the cache for 16 seconds, per card and owner. The widget call is repeated only after a connection failure, never after an answer |
| 3-D Secure code storage | Encrypted in the cache for at most 10 minutes, never in the database, logs, push payloads or events; Telescope ignores the webhook, code endpoint and hosted pages |
| Page numbers | Card transaction pages start from 0; crypto-transaction pages from 1 |
| Test fakes for an outage | `LepoClient::read()` retries twice, so a fake needs three failures; `Http::fake()` stubs accumulate (first match wins), so use one fake with response sequences |
| Opening a card at Lepo (`POST /cards`) | Lepo takes the 1 USD issue fee on every create call, even one it refuses (2026-12-03: six fees in six minutes, no card). `LepoCardLifecycle` asks once per card and records it in `cards.metadata.lepo_create` (sent, refused or unclear, with Lepo's code); after that only the free find by `externalCardId` runs. A refusal stops the top-up as `CARD_OPEN_REFUSED`, an unclear answer as `CARD_OPEN_UNCLEAR` after an hour, and such a card takes no new top-up (`ERR_CARDS_030`). `cardTypeId` is the tier link id (`cardTypeId` in `/tiers/card-tier/{tier}`), not the card type id |
| Calling the production Lepo API | Read-only checks only; there is no sandbox |
| Withdrawal destination | Server-picked from `blockchain_addresses` (`user_uuid`, Privy `privy_smart_account`, newest; 24 h cool-down) and copied onto the row; a request body with `destination_address`/`address`/`to` is refused (`ERR_CARDS_036`). Never read the address from anywhere but the row after the start |
| Withdrawal minimum at Lepo | Lepo refuses a USDC withdrawal under 10 USDC (`INVALID_CRYPTO_WITHDRAWAL_REQUEST`; read-only `GET /transfers/withdrawals/validate` says `AMOUNT_TOO_SMALL`). `LEPO_WITHDRAWAL_MIN_USDC` (default 10) raises the estimate's `min_amount` and refuses a smaller `withdraw_all` before the unload; the pipeline stops with `BELOW_PROVIDER_MINIMUM` before the request. An unload answer without amounts is checked against the `card_unload` record instead of stopping |
| Withdrawal money calls | Unload, exchange, request and confirm each save a UUID key before the call and are never repeated after an unclear answer: reads decide (15 min), else `needs_attention`. A timed-out request needs `cards:resolve-withdrawal resume` (repeats once, same key); a clearly refused one (`WITHDRAWAL_REFUSED`) resumes with a new key and a fresh attempt. The exchange settles after its answer, so the request waits until USDC `availableBalance` covers `usdc_balance_before` plus the amount (`USDC_SETTLING`, `needs_attention` `USDC_NOT_SETTLED` after an hour); on a repeat a short balance stops at once (`USDC_SPENT_BY_EARLIER_REQUEST`). The emailed code is never stored, logged or queued; Telescope ignores the confirm path |
| Card PIN in our systems | Never. `PUT /api/v1/cards/issued/{id}/pin` (`LepoCardPins`, switch `CARD_LEPO_PIN_ENABLED`) passes it to Lepo once. The route has no `idempotency.required` (the idempotency table keeps a hash of the body, and a 6-digit PIN can be read back from it), Telescope ignores the path, and only `metadata.pin_set_at` is kept. Rules: 6 digits, no digit three times in a row, no three digits in a row going up or down (890 and 098 count) |
| Creating a same-named event | `card.state_changed` already exists for FinCard (`{card_id, status, balance_cents}`); reuse events by name |
| Zelta's top-up fee (pricing phase 2) | `TopUpZeltaFee::decide()` sets it once at the top-up start (`card_topups.zelta_fee_cents`, `zelta_card_price_cents`, `zelta_owes_cents`, `zelta_fee_wallet`); the estimate calls it with the same inputs and the send quote and EVM prepare read it from the row (`TopUpFeeForSend`), so never recompute it. Charged only with `PRICING_TOPUP_FEES_ENABLED`, a valid `PRICING_FEE_WALLET_EVM` and `X-Client-Capabilities: topup_fee_v1` on that request. A fee row with a build lacking the capability refuses prepare (`TOPUP_FEE_UNSUPPORTED_CLIENT`); a removed fee wallet refuses it (`FEE_WALLET_UNAVAILABLE`). Only one send may carry a top-up's fee: submit claims `card_topups.zelta_fee_send_id` (`TopUpFeeClaims`), a second live send gets 409 `TOPUP_FEE_ALREADY_SENT`, a refusal before broadcast gives the claim back, and a top-up with a live fee send cannot be cancelled. The card price counts as taken only by a fee send that went out (submitted or confirmed). EVM shape: `executeBatch` of `transfer(deposit, amount)` then `transfer(feeWallet, cents × 10^4)`; no fee on Solana. The app must pin the fee wallet before the switch goes on |

## IAP / Subscriptions (v7.13.0+)

Plan B mobile-driven subscriptions (Apple App Store + Google Play). Entry point: `POST /api/v1/subscription/iap/verify` (prefix is **singular** `subscription`). Domain: `app/Domain/Subscription/`. Persistence: `subscriptions`, `iap_subscriptions`, `processed_webhook_events`, `revenue_outbox_events`, `revenue_events`, `trial_card_fingerprints`, `subscription_consent_log`.

- All IAP conflict states surface as **HTTP 409 `ERR_SUB_002`** with `conflict.kind` (`two_stores_active` / `different_zelta_user` / `family_sharing_unsupported` / `stale_receipt`) + `attemptedSource` + `existingSubscription{ source, currentPeriodEndsAt }`. Mobile branches on `kind`; do not introduce new `ERR_SUB_*` codes for IAP conflicts.
- Apple JWS chain validation pins to Apple Root CA G3 at `storage/app/apple/AppleRootCA-G3.cer` (fingerprint `63343ABF…E9179`). `APPLE_JWS_VERIFICATION_BYPASS=true` is staging-only and rejected in production.
- Webhook ingestion is idempotent via `processed_webhook_events (provider, event_id)` unique index — both Apple App Store Server Notifications V2 and Google Play RTDN flow through the same pseudonymisation + outbox path.
- Pro gifts (`pro_gifts`, `ProGifts`, `subscription:gift-pro` or admin → Users → Give Pro gift): an operator gives Pro for 1 to 24 months. `SubscriptionProjection` shows a gift only while nothing paid gives Pro (plan `pro_gift`, source `gift_code`, status `active`, `cancelled_at_period_end` true). The conflict gates and trial eligibility ignore gifts. Early prices (`user_feature_grants` `early_prices`, `pricing:early-prices`) turn the top-up fee and the `zelta_pro` offer on for one person before the start date.
- Receipts are HMAC-pseudonymised by `IapReceiptPseudonymiser` using `IAP_RECEIPT_PEPPER` before persistence or logging. **Never rotate the pepper** — it's one-way; rotation breaks recovery of all pre-rotation receipts.

| Pitfall | Fix |
|---|---|
| Dropping `existingSubscription` for stale-receipt / family-sharing cases | Mobile hard-requires the field for every `ERR_SUB_002`. Use `existingSubscriptionFromVerified()` to derive it from the receipt's reported source + expiry when there's no on-file subscription |
| New `ERR_SUB_*` code for an IAP conflict | Route through `ERR_SUB_002 { conflict: { kind } }` instead. Mobile's `subscriptionConflict.ts` returns null for any other code |
| `IAP_RECEIPT_PEPPER` empty in prod | `IapReceiptPseudonymiser::pseudonymise()` hard-throws `RuntimeException` on first call. Generate via `openssl rand -hex 32`; set before first verify request |
| Apple JWS verification bypass slips into prod | `APPLE_JWS_VERIFICATION_BYPASS=true` is the auth bypass for the entire Apple IAP surface. Guard at deployment time (env diff, smoke test that prod verifier rejects a known-bad JWS) |
| Privy `/passwordless/*` returns 403 "Must specify origin" | `PrivyEmailOtpClient` sends `Origin: <web origin>` from `config('privy.web_origin')` (env: `PRIVY_WEB_ORIGIN`, falls back to `app.url`). Origin must also be on Privy dashboard → Allowed origins. Mobile JWT path is unaffected |
| `POST /api/v1/notifications/register-device` returns 409 after a Privy account switch | `MobileDeviceService::registerDevice` only blocks reassignment for **credential-bound** devices (`biometric_enabled` or `passkey_enabled`) — those still throw `DeviceTakeoverAttemptException` → **HTTP 409 + `DEVICE_REGISTERED_TO_DIFFERENT_USER`**. Push-only devices (no bound credentials) are reassigned automatically on re-registration, with an audit row written to `device_reassignment_log`. Recovery for credential-bound devices: operator-only `php artisan mobile:reassign-device --device-id=X --to-user=Y --operator-email=Z --confirm` (never raw SQL) |

## Bridge.xyz Ramp (v7.15.0+)

Primary v1 fiat ↔ stablecoin rail (bank transfers in, USDC on Polygon out; onramp only, offramp in v1.1). Domain: `app/Domain/Compliance/Kyc/` (Kyc abstraction lives under Compliance, not its own top-level domain) + `app/Infrastructure/Bridge/` (HTTP client + webhook verifier shared between Ramp + Kyc). Persistence: `bridge_customers`, `ramp_sessions` (gains `deposit_instructions` encrypted + `source` enum).

- **Webhook URL**: `POST /api/v1/webhooks/bridge` — single endpoint for both KYC (`customer.kyc_link_*`) and ramp (`virtual_account.activity`, `transfer.*`) events. Event-level dedupe via `processed_webhook_events (provider='bridge', event_id)`. Configure Bridge dashboard to POST here.
- **Ramp gate**: `/api/v1/ramp/*` uses `require.ramp.kyc` (`RequireRampIdentityCheck`). With `RAMP_PROVIDER=bridge` it needs `bridge_customers.kyc_status=approved` (Bridge's own check), not the Ondato `users.kyc_status`; other providers keep the Ondato check. A refusal is 403 `ERR_KYC_REQUIRED`.
- **Setup endpoints** (mobile-facing, no `require.kyc` middleware): `GET /api/v1/user/bridge-setup-status` + `POST /api/v1/user/bridge-kyc-link`. Lazy Bridge customer creation on first kyc-link request with `Idempotency-Key: bridge_customer:{user_id}`.
- **Markup mechanism** (ADR-0006): per-customer `developer_fee_bps` on Bridge customer record — Free=75, Pro=0. Auto-PATCHed via `SubscriptionTierChanged` event listener wired in `KycServiceProvider::boot`. Operator command `bridge:sync-dev-fee` for manual reconciliation.
- **VA provisioning**: auto-triggered on `customer.kyc_link_completed` if user has a Polygon address in `blockchain_addresses`; if not, `BlockchainAddressBridgeObserver` retries when the address is registered later.
- **WS events** on `private-user.{userId}`: `bridge.kyc.completed`, `bridge.kyc.rejected`, `bridge.virtual_account.ready`. Push notification fallback fires on the two KYC terminals only (per the locked grilling decision in PR #1090 reply).
- ADRs: `docs/adr/0005-bridge-xyz-over-stripe-crypto-onramp.md` (why Bridge, not Stripe Crypto Onramp); `docs/adr/0006-bridge-developer-fees-as-markup-mechanism.md` (how the 0.75% Zelta markup physically flows). Ops runbook: `docs/operations/bridge-ramp.md`.

| Pitfall | Fix |
|---|---|
| `users.kyc_status` confused with Bridge KYC | `users.kyc_status` is **Ondato/TrustCert** (existing). Bridge KYC state lives in `bridge_customers.kyc_status` — partitioned per §7.5 of the brief. Never conflate the two |
| `blockchain_addresses.user_id` lookup returns no row | The FK is `user_uuid` (links to `users.uuid`), NOT `user_id`. `BridgePostKycHandler` and `BlockchainAddressBridgeObserver` both use `where('user_uuid', $user->uuid)` |
| Bridge webhook signature scheme | `BridgeWebhookVerifier` verifies Bridge's current **asymmetric** scheme: header `X-Webhook-Signature: t=<unix_ms>,v0=<base64>`, RSA-SHA256 over `<t>.<body>` against the per-endpoint public key in `BRIDGE_WEBHOOK_PUBLIC_KEY` (accepts raw PEM, `\n`-escaped, or base64-of-PEM). Legacy HMAC (`Bridge-Signature`/`X-Webhook-Signature: t=<sec>,v1=<hex>` keyed by `BRIDGE_WEBHOOK_SECRET`) kept as auto-detected fallback for tests/older tenants; inert in prod where no secret is set. Still confirm against a real sandbox payload before go-live (timestamp-units/RSA-padding unverified against live bytes) |
| `RAMP_PROVIDER=stripe_bridge` still in deployed `.env` | Recognised as a deprecated alias (logged warning) that resolves to `stripe_crypto_onramp` (the renamed scaffolding from ADR-0005). Update `.env` to the canonical name; alias removal in v1.1 |
| `BridgeWebhookVerifier` dev passthrough | Fires only when BOTH `BRIDGE_WEBHOOK_PUBLIC_KEY` and `BRIDGE_WEBHOOK_SECRET` are empty: accepts any well-formed request in non-production, fails closed (401) in production. Set `BRIDGE_WEBHOOK_PUBLIC_KEY` (the current platform credential) before going live |
| Bridge offramp (`type=off`) throws `OfframpNotAvailableException` | v1 is bank-rail onramp only per the brief. `POST /api/v1/ramp/session` maps it to **HTTP 422 + `OFFRAMP_NOT_AVAILABLE`** (never a 500). Offramp lands in v1.1 alongside SWIFT support and additional networks (Solana, Base, Arbitrum) |
| VA never gets created after KYC approval | User had no Polygon `blockchain_addresses` row at KYC-completion time. `BlockchainAddressBridgeObserver` auto-retries when the address is registered; if the row already exists, run `php artisan bridge:inspect-user X` (email is positional) to confirm state and re-trigger by deleting + re-creating the address (or call `BridgePostKycHandler::tryProvisionVirtualAccount` from tinker) |
| Cross-domain ordering | KycServiceProvider attaches a second observer on `BlockchainAddress` (separate from Wallet/BlockchainAddressObserver which handles Helius/Solana sync). The two observers fire independently; don't merge their concerns |

## RAILGUN Non-Custodial Privacy (v7.16.0+)

RAILGUN privacy is **non-custodial** (device holds all keys, like Wallet Send). Proving can't be delegated without surrendering custody, so the device proves on-device (embedded `@railgun-community/wallet` v10 + native Groth16 prover, Railway-style); the backend only runs support services. Design: `docs/superpowers/specs/2026-06-20-railgun-noncustodial-design.md`. Mobile guide: `docs/RAILGUN_MOBILE_INTEGRATION.md`. Infra runbook: `docs/operations/railgun-infra.md`.

- **Backend support endpoints** (all under `/api/v1/privacy/*`, `auth:sanctum`): `POST /wallet/register` (device registers its PUBLIC `0zk` address — server stores NO seed; `railgun_wallets` has no seed column), `GET /engine-config` (SDK-exact bootstrap: `FallbackProviderJsonConfig`, `NetworkName`, POI node URLs, `TXIDVersion` — directly consumable by `startRailgunEngine`/`loadProvider`).
- **RPC proxy**: `POST /api/v1/privacy/rpc/{network}` is authed by a **signed URL** (not Sanctum — the SDK's `loadProvider` takes a plain URL string, no header injection). `engine-config` mints it when `RAILGUN_RPC_UPSTREAM_*` is set; the key stays server-side. Method-whitelisted (reads + `eth_sendRawTransaction`), per-user `railgun-rpc` limiter keyed on the signed `u`.
- **Status**: backend Phase 0, Phase 1 and Phase 3 shipped; the on-device engine (mobile, Phase 2) is gated on a de-risking spike (incl. a Privy signature-determinism check that decides the seed model).
- **Phase 3 removed the custodial path** (2026-12, no funded custodial wallets existed): `RailgunBridgeClient`, `RailgunPrivacyService` (server seed from `app.key`), `RailgunZkProverService`, `RailgunMerkleTreeService`, the delegated-proof stack (`DelegatedProofService`, job, model, events, controller, GraphQL `delegatedProofJob(s)`/`requestDelegatedProof`/`cancelDelegatedProof`, Filament resource), the `RejectCustodialPrivacyInProduction` middleware, the endpoints `shield`, `unshield`, `transfer`, `viewing-key`, `proof-of-innocence` (+ `/verify`), `delegated-proof*`, `delegated-proof-types` (now 404), the `railgun_wallets.encrypted_mnemonic` column (the now unused `delegated_proof_jobs` table is kept until its rows are checked), and the `RAILGUN_BRIDGE_*` / `DELEGATED_PROVING_*` env keys. `ZK_PROVIDER`/`MERKLE_PROVIDER=railgun` is no longer a provider: it falls back to demo and `ops:verify-env` FAILs it (`privacy.railgun.providers`). `balances`, `total-balance`, `transaction-calldata` and `transactions/{id}/tx-hash` stay as demo responses; `GET /transactions` lists the user's `privacy_transactions` rows.

| Pitfall | Fix |
|---|---|
| `artifact_base_url` from engine-config doesn't work | The v9/v10 SDK **hardcodes its IPFS artifact gateway** — `startRailgunEngine` does NOT consume `artifact_base_url`. The mirror is only used if the app's OWN `ArtifactStore.get()` fetches from it on a cache miss |
| `base` network rejected in railgun mode | RAILGUN supports `ethereum/polygon/arbitrum/bsc` only (bsc → `NetworkName` `"BNB_Chain"`). `GET /networks` is the runtime source of truth; the OpenAPI enum was corrected in v7.16.0 |
| Provider API key in `RAILGUN_RPC_*` | That value is served to clients. Use `RAILGUN_RPC_UPSTREAM_*` (proxied, key server-side) instead; `engine-config` defensively drops a client RPC URL that looks like it embeds a credential |
| RPC proxy returns 403 mid-session | The signed URL expired (TTL capped [60,900]s). The app must **refetch `engine-config`** and rebuild the provider |
| Re-adding a server-side shield/unshield/transfer or prover | Don't — it would re-cement custody. Shield, unshield, transfer and their proofs happen on-device (Phase 2); the server never derives a seed, a `shieldPrivateKey` or a viewing key |

## Notes

- Exchange rates: production uses `AlchemyPriceProvider` (crypto, via `NativeTokenUsdPrices`) and `EcbReferenceRateProvider` (fiat, ECB daily reference rates); the made-up `MockExchangeRateProvider` is for the demo and tests only (`EXCHANGE_MOCK_ENABLED`, and `ops:verify-env` FAILs if it is on in production). Stored rows carry the answering provider's name as `source`
- Feature pages: only visible when `SHOW_PROMO_PAGES=true` (demo mode); production shows app landing page only
- Zelta prices and the Terms: a new or higher Zelta fee needs 30 days' notice (Terms 4.2 and 13). `PRICING_NOTICE_AT` publishes the new Terms text and `/prices` (`PricePage`, words from `PriceList`) and counts only when `PRICING_STARTS_AT` leaves 30 full days after it. `PriceList::pricesInForce()` (start passed after such a notice) gates the global fee switch and the Zelta Pro sale; `ops:verify-env` FAILs `PRICING_TOPUP_FEES_ENABLED` before it. The notice must really go out on its day (deploy, email, in-app card), and a later price rise needs a new notice day
- Protocol subdomains: use single-level names (`x402.zelta.app`, `mpp.zelta.app`), proxied in Cloudflare. Cloudflare's standard certificate does not cover `x402.api.zelta.app`, and serving that name unproxied exposes the server IP. The app routes any host starting with `x402.` or `mpp.`
- Sitemap: dynamic via `SitemapController`, gated by `SHOW_PROMO_PAGES` — no static sitemap.xml needed
- GraphQL schemas: must be imported in `graphql/schema.graphql` to be registered with Lighthouse
- DeFi connectors: use `UsesDeFiConfig` trait for shared `resolveTokenAddress()`/`getRpcUrl()` methods
- New packages: add PSR-4 to root `composer.json` autoload-dev, then `composer dump-autoload`
- Parallel agents: avoid touching `composer.json`, `bootstrap/app.php` from multiple agents (merge conflicts)
- Feature pages: always update version badge + features/index.blade.php when shipping new features
- Always work in feature branches
- Ensure GitHub Actions pass before merging
- Never create docs files unless explicitly requested
- Prefer editing existing files over creating new ones
- New domains: always add `#import {domain}.graphql` to `graphql/schema.graphql` — schemas are invisible without it
- New domains: update domain count in public views (welcome, about, pricing, developers) and CLAUDE.md
- New domains: add env vars to `.env.production.example` and `.env.zelta.example`
- Use Serena memories for deep architectural context when needed
- Solana constants: `SolanaTokens::KNOWN_MINTS` and `SolanaCacheKeys::balance()` in `app/Domain/Wallet/Constants/`
- Solana webhook: always uses Helius (`HeliusWebhookSyncService`), Alchemy handles EVM only
- Solana tx processor: `HeliusTransactionProcessor` handles all Solana transaction parsing
- EVM tx processor: `EvmTransactionProcessor` mirrors inbound EVM transfers to `blockchain_address_transactions` + `activity_feed_items` (counterpart of `HeliusTransactionProcessor`); `evm:backfill-transactions` seeds pre-mirror history via the Alchemy Transfers API
- Webhook controllers: Helius handles Solana, Alchemy handles EVM — both send FCM push via `PushNotificationService` and mirror transactions via their respective processors
- Inbound Solana dust: native-SOL transfers below `WALLET_SOLANA_DUST_MIN_INBOUND_SOL` (default 0.001 SOL) are recorded for audit but kept out of the activity feed + push (address-poisoning spam). Token transfers are never filtered
- Admin wallet visibility: `UserResource` has read-only relation managers for wallet addresses, blockchain transactions, and wallet sends — support opens a user to see their crypto activity
- Alchemy webhook signing keys: stored in `webhook_endpoints` table (managed by `AlchemyWebhookManager`), not env vars
- EVM deposit watching: `BlockchainAddressObserver` adds every EVM `blockchain_addresses` row (active or not) to the Alchemy address-activity webhooks, next to the relayer smart accounts; `evm:sync-webhooks` (`--dry-run` first) adds the ones that already exist. Needs `ALCHEMY_NOTIFY_TOKEN`
- Test tables: use `Tests\Traits\CreatesSolanaTestTables` trait for in-memory SQLite schema in webhook/wallet tests
- Multi-connection tests: `tests/MultiConnection/` — runs against real MySQL with `database.force_real_tenant_connection=true` so models with `UsesTenantConnection` use a separate MySQL session. Required check on PRs. See `docs/superpowers/specs/2026-04-26-multi-connection-test-infrastructure-design.md`.
- Parallel agent merges: always check for duplicate `use` imports after merging agent branches
- Operations monitoring: `App\Domain\Monitoring\Operations\OperationsStatus` holds the checks behind `GET /api/v1/ops/health` (token `OPS_HEALTH_TOKEN` in `X-Ops-Token`, 503 on a failed check) and Admin → System → Operations. Scheduled jobs record runs through `OperationsMarks` (table `operations_marks`, so `cache:clear` cannot hide a failure), and a success pings `OPS_HEARTBEAT_*_URL`. A new check reads our own database or cache only, never a provider, because the monitor asks every few minutes. A deploy's maintenance mode answers 503 there and holds back the scheduler heartbeat, so the BetterStack monitor and heartbeats need a grace period longer than a deploy
- Reviewer accounts: operator-only tool for app-store review submissions — see `docs/operations/reviewer-accounts.md`. Bypasses are scoped via `account_flags` table; the daily sweep runs at 00:10 UTC via `routes/console.php`.
