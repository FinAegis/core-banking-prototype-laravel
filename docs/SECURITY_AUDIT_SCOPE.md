# Security Audit Scope — FinAegis/Zelta v7.19.2

**Prepared**: 2026-03-29
**Updated**: 2026-06-11 (v7.15.0 — added post-v7.10 surfaces: public MCP server, non-custodial wallet send, IAP verify, Bridge.xyz ramp)
**Updated**: 2026-11-23 (v7.18.0 — added the non-custodial RAILGUN support endpoints, the card provider layer with Lepo Finance, card top-ups and 3-D Secure codes, and the wallet send outcome handling)
**Updated**: 2026-11-24 (v7.18.1 — added the MCP consent spending limit and the asset transfer and conversion money path)
**Updated**: 2026-11-30 (v7.19.2 — added card withdrawals, the single balance ledger, the mobile feature and SSL pin endpoints and the HyperSwitch deposit webhook, and corrected the description of the hybrid encryption service)
**Platform**: PHP 8.4 / Laravel 12 / MySQL 8 / Redis
**PHPStan Level**: 8 (strict)
**Domain Modules**: 61 bounded contexts (DDD)
**Route Count**: ~1,500 registered routes
**GraphQL Schemas**: 45 `#import` lines in `graphql/schema.graphql` (43 domain schemas plus `directives.graphql` and `subscriptions.graphql`)

---

## Target Overview

FinAegis is an open-source reference platform for core banking software. It has 61 domain modules. They cover payment processing (x402, MPP and AP2), card issuance, cross-chain and DeFi bridging, zero-knowledge proofs, an experimental hybrid encryption service and multi-tenant team isolation. The code also models stablecoin reserves, inter-bank transfers, lending, compliance and anti-money-laundering (AML) screening, and fraud detection.

Zelta is the hosted non-custodial wallet built on FinAegis. Its production site switches most of the reference modules off. `.env.zelta.example` sets `MODULES_DISABLED="Banking,Basket,Cgo,CrossChain,DeFi,FinancialInstitution,Governance,ISO20022,ISO8583,Interledger,Ledger,Lending,Microfinance,OpenBanking,PaymentRails,Stablecoin,Treasury,VirtualsAgent"`, `TRADING_ENABLED=false`, `SHOW_PROMO_PAGES=false` and `SMS_ENABLED=false`, and MPP stays off by default. The standards modules work at the message layer and in demo mode, and they are not connected to any bank, card scheme or regulator. An audit of the production deployment should therefore weight the Zelta surfaces (wallet, MCP server, subscriptions, ramp, cards and privacy support) above the reference modules. The reference modules stay in scope because anyone can deploy them.

---

## In-Scope

### Authentication & Authorization
- Sanctum token auth (API) with method-based scope enforcement (GET->read, POST/PUT/PATCH->write, DELETE->delete)
- Session auth (web) with CSRF protection (`VerifyCsrfToken` middleware)
- WebAuthn/FIDO2 passkeys with throttling (5 attempts/minute)
- Two-factor authentication (required for admin via `RequireTwoFactorForAdmin`)
- Team-based multi-tenancy isolation (`InitializeTenancyByTeam` with membership verification)
- Role-based access control (admin/user) via `is_admin` middleware
- API key authentication (`AuthenticateApiKey`, `AuthenticateApiOrSanctum`)
- Agent DID authentication (`AuthenticateAgentDID`, agent scopes, agent capabilities)
- Partner authentication (`PartnerAuthMiddleware`) for BaaS integrations
- IP blocking (`IpBlocking`, `CheckBlockedIp`)
- Token expiration checks (`CheckTokenExpiration`)
- Rate limiting on auth endpoints (`api.rate_limit:auth`)

### Payment Processing (CRITICAL)
- **x402 USDC payment flow**: Facilitator settlement, Solana HSM signing (Ed25519), EIP-712 signing, 8 EVM+Solana networks
- **MPP multi-rail payments**: Stripe, Tempo, Lightning, Card, x402 fallback
- **AP2 payment protocol**: Google-compatible payment mandates
- **JIT funding** for card authorization (2000ms latency budget) — balance check + hold creation
- **Spend limit enforcement** per card token
- **Payment intent service** for mobile payments
- **Webhook signature verification** for Stripe, Coinbase, Paysera, Santander, Open Banking and Marqeta (HMAC-SHA256/SHA512), and for the newer providers listed in their own sections (Bridge, Lepo, FinCard, Apple, Google Play, HyperSwitch, Helius and Alchemy)
- **Protocol subdomains**: `x402.*` and `mpp.*` (for example `x402.zelta.app`) auto-apply payment middleware. Two-level names such as `x402.api.zelta.app` are not covered by Cloudflare's standard certificate, so they are not used.
- **WebSocket paid channels**: `ws.payment` middleware for subscription-based channel access
- **Idempotency middleware** with cache-based deduplication and atomic locking

### Financial Operations
- **Card issuance** through the `CardIssuerInterface` adapters (Demo, Marqeta and FinCard are selectable with `CARD_ISSUER`, default `demo`; a Rain adapter class exists but is not wired in) with JIT funding, spend limits and card provisioning. Since v7.18.0 there is also a provider-neutral card layer with Lepo Finance as its first provider (see the v7.16.0 to v7.18.1 section below).
- **Bank account connections** via Open Banking/PSD2 (Santander, generic Open Banking)
- **Inter-bank transfers** with state machine transitions
- **Cross-chain bridging**: Wormhole and Circle CCTP adapters with quote comparison
- **DeFi operations**: Uniswap V3 swaps, Aave V3 lending/borrowing
- **Stablecoin reserve management** with event sourcing
- **Treasury management** with portfolio event sourcing
- **Lending** with loan aggregates, repayment schedules
- **On-ramp**: Bridge.xyz bank transfers (`RAMP_PROVIDER=bridge`) with async webhook processing. The Stripe Crypto Onramp adapter remains as scaffolding, and the off-ramp is not available yet.
- **Batch processing** with event sourcing
- **CGO operations** (Continuous Growth Offering investment management, demo only)

### New Domains (v7.2.0–v7.5.0) — Added in v7.7.0 Audit Scope
- **ISO 20022** (`app/Domain/ISO20022/`): SEPA/SWIFT message generation and parsing (pain, pacs, camt families). XML schema validation, namespace handling, XSD conformance. Input: raw message XML; risk surface: XXE injection, schema validation bypass.
- **Open Banking PSD2** (`app/Domain/OpenBanking/`): Berlin Group standard account/payment APIs. OAuth2 PKCE flow, consent management, session nonce (cache-based, single-use). Risk: OAuth state fixation, consent scope escalation, account enumeration.
- **ISO 8583** (`app/Domain/ISO8583/`): ATM/POS message codec (encode/decode), authorization/reversal/settlement handlers. Risk: bitmap overflow, field-length manipulation, response code spoofing.
- **US Payment Rails** (`app/Domain/PaymentRails/`): ACH (NACHA), Fedwire, RTP, FedNow file generation and routing. Risk: routing number validation bypass, NACHA file injection, duplicate payment via idempotency gaps.
- **Interledger Protocol** (`app/Domain/Interledger/`): ILP packet routing and streaming payments. Risk: packet amount manipulation, connector trust misconfiguration.
- **Double-Entry Ledger** (`app/Domain/Ledger/`): GL posting with double-entry invariant, TigerBeetle and Eloquent drivers, reconciliation. Risk: unbalanced entry bypass, reconciliation discrepancy suppression, driver fallback exploitation.
- **Microfinance Suite** (`app/Domain/Microfinance/`): Group lending, loan provisioning (IFRS), share accounts, teller vault, field officer collections. Risk: group liability bypass, provisioning classification manipulation, vault imbalance.

### Post-v7.10 Surfaces — Added in v7.15.0 Audit Scope
- **Public MCP Server** (`app/Domain/MCP/`, v7.11.0+): Internet-facing JSON-RPC endpoint at `mcp.zelta.app/mcp` with minimal middleware (no CSRF, no Sanctum, no web session). OAuth AS is Laravel Passport extended with **Dynamic Client Registration** at `/oauth/register` (anonymous client creation by design); `McpOAuthGuard` resolves bearer tokens and calls `Auth::shouldUse('api')`. Tool catalog in `config/mcp.php` with per-tool kill-switches (`MCP_TOOL_*`) and a per-user daily spending limit (`MCP_DEFAULT_DAILY_LIMIT_MINOR`, default $500) on payment-class tools (`payments:write`, `ramp:write`, `sms:send`). Risk surface: DCR abuse/registration flooding, redirect-URI validation bypass (validator is strict on literal `127.0.0.1`), scope escalation (snake_case scope strings, case-sensitive `Scope::can()`), spending-limit bypass via tools not flagged `is_payment` (`exchange.trade` is deliberately uncounted today), prompt-injection-driven tool misuse by the calling agent, subdomain route-ordering confusion in `bootstrap/app.php`.
- **Non-Custodial Wallet Send** (`app/Domain/Wallet/Services/Send/`, `app/Domain/Auth/Services/PrivyJwtVerifier.php`, v7.12.0+): Privy JWT → Sanctum token bridge at `POST /api/v1/auth/privy-login` (ES256 via JWKS fetched from Privy and cached; `iss`/`aud`/expiry enforced; `PrivyAccountLinker`: lookup by `privy_user_id`, else link the account with the same verified email, else create). Send flow is prepare/submit: backend builds the unsigned Solana message or ERC-4337 UserOp hash (Pimlico-sponsored), device signs, backend co-signs (Solana fee payer) and broadcasts. Risk surface: JWT forgery/issuer confusion against the JWKS cache, account takeover via `privy_user_id` collision or address-registration spoofing (`POST /api/v1/wallet/addresses` trusts the authenticated session), sponsorship abuse (platform pays gas — capped per-user 30/day, global 5000/day, cache-counter based so a cache flush resets counts), submit-time signature substitution, idempotency-key replay on prepare/submit.
- **IAP Verify Surface** (`app/Domain/Subscription/Iap/`, v7.13.0+): `POST /api/v1/subscription/iap/verify` accepts client-supplied store receipts. Apple receipts are JWS-validated with the x5c chain pinned to Apple Root CA G3 (`storage/app/apple/AppleRootCA-G3.cer`); Google purchase tokens are verified server-side against the Play Developer API; store webhooks (Apple V2 JWS, Google RTDN with OIDC bearer) dedupe via `processed_webhook_events`. Risk surface: receipt forgery / JWS chain bypass, the `APPLE_JWS_VERIFICATION_BYPASS` staging flag (ignored + logged in production, FAILed by `ops:verify-env` — verify the production gate cannot be sidestepped), account-binding bypass (`appAccountToken`/`obfuscatedAccountId` is best-effort and accepted when absent), replay of valid receipts across accounts (conflict matrix ERR_SUB_002), `IAP_RECEIPT_PEPPER` handling (one-way pseudonymisation pepper — compromise or rotation breaks post-erasure webhook matching).
- **Bridge.xyz Ramp** (`app/Domain/Compliance/Kyc/` + `app/Infrastructure/Bridge/`, v7.15.0+): Single webhook endpoint `POST /api/v1/webhooks/bridge` for KYC and ramp events, verified against Bridge's asymmetric scheme (`X-Webhook-Signature: t=<unix_ms>,v0=<base64>`, RSA-SHA256 over `<t>.<body>` with the per-endpoint public key) with a legacy HMAC fallback; dev passthrough only when BOTH credentials are empty AND non-production. Virtual-account provisioning auto-triggers on `customer.kyc_link_completed` against the user's Polygon address in `blockchain_addresses`; per-customer `developer_fee_bps` (Free=75/Pro=0) is PATCHed on `SubscriptionTierChanged`. Risk surface: webhook signature scheme drift / replay (timestamp units unverified against live bytes), forged `virtual_account.activity` deposits if verification regresses, VA provisioning race against address registration, dev-fee tampering (anything that can emit `SubscriptionTierChanged` or mutate tier state zeroes the 0.75% markup), encrypted `deposit_instructions` handling, KYC-state confusion between `users.kyc_status` (Ondato) and `bridge_customers.kyc_status`.

### Surfaces Added in v7.16.0 to v7.18.1
- **Non-custodial RAILGUN support** (`app/Domain/Privacy/`, `app/Http/Controllers/Api/Privacy/`, v7.16.0+): The device registers its public `0zk` address at `POST /api/v1/privacy/wallet/register`, and the server stores no seed. `GET /api/v1/privacy/engine-config` returns the on-device engine settings. `POST /api/v1/privacy/rpc/{network}` is a JSON-RPC proxy that keeps the provider key on the server. It is authorised by a signed URL instead of Sanctum, because the SDK cannot send a header. The URL lives between 60 and 900 seconds, and only read methods and `eth_sendRawTransaction` pass. The old custodial endpoints (`shield`, `unshield`, `transfer`, `viewing-key`, `proof-of-innocence`, `delegated-proof`) still exist, but `RejectCustodialPrivacyInProduction` makes them return `501` in production. Risk surface: replay of a signed RPC URL within its lifetime, method whitelist bypass (including JSON-RPC batches), provider key leakage into logs or responses, the custodial middleware missing from a route, address registration spoofing across accounts.
- **Card provider layer and Lepo Finance** (`app/Domain/CardIssuance/Providers/`, `app/Infrastructure/Lepo/`, v7.18.0+): Cards are built for a closed pilot and stay off until `CARD_PROVIDERS_ENABLED=lepo` is set (`CARD_PROVIDER_LEPO_PILOT_ONLY`, `CARD_PROVIDER_LEPO_PILOT_USERS`). `POST /api/v1/webhooks/lepo` checks `X-LepoFinance-Signature`, a hex HMAC-SHA256 of the raw body, and has no timestamp in the signed data. Card numbers are shown only on the card partner's secure page. 3-D Secure codes arrive by webhook, are kept encrypted in the cache for at most ten minutes, are never written to the database or the logs, and are released only through `GET /api/v1/cards/issued/{card}/3ds/code`. Risk surface: webhook replay (no timestamp), forged card or 3-D Secure events, reading another user's 3-D Secure code or card details, pilot gating bypass.
- **Card top-ups** (v7.18.0+, off through `CARD_TOPUPS_ENABLED=false`): "Add to card" moves USDC from the user's wallet to the card. A pipeline finds the deposit, converts it to US dollars and loads the card. Lepo's conversion and load calls cannot be repeated safely, so the code never repeats them, and an unclear result stops for an operator (`cards:resolve-topup`). Risk surface: double conversion or double load under retries or concurrent workers, crediting a top-up from a deposit that belongs to another user or another top-up, operator command misuse.
- **FinCard** (`app/Infrastructure/FinCard/`): `POST /api/v1/webhooks/fincard` verifies an RSA-SHA256 signature over the raw body. `fincard:reconcile-balances` reconciles balances on a schedule.
- **MCP consent spending limit** (v7.18.1+): The consent screen's daily spending limit is saved by `CaptureMcpConsentLimit` when Passport accepts the approval. The limit belongs to the user's approval of the client, not to one access token, so a refreshed token shares the same allowance. A token without a user still fails closed with `NO_POLICY`. Only the offered values are accepted, and an unknown value gets the configured default. Risk surface: setting a limit that was not offered on the screen, resetting the spent amount by approving again or refreshing a token, a limit saved for the wrong client.
- **Asset transfers and conversions** (v7.18.1+, ledger since v7.19.0): Asset transfers, wallet currency conversions and GCU buy and sell move balances. Every custodial balance change is one `LedgerPostingService` posting with a unique reference. The account event stream decides the balance, and `account_balances` is its projection. Amounts are rescaled by each asset's precision with bcmath, and a retried conversion returns the booked result. `ledger:verify-balances` logs CRITICAL when a balance drifts from its stream. Risk surface: rounding or precision errors between assets, double booking under retries, overdrawing through concurrent requests.
- **Wallet send outcome handling** (v7.18.0+): A send whose outcome is unclear after a timeout or a server error stays `submitted` until the chain settles it. A second submit for the same intent while the first is running gets `409 SUBMIT_IN_PROGRESS` through a cache lock. Risk surface: a send marked failed while it still lands, lock expiry allowing a double broadcast, settlement logic that fails a send which later confirms.

### Surfaces Added in v7.18.2 to v7.19.2
- **Card withdrawals, "Send to wallet"** (`app/Domain/CardIssuance/Providers/Lepo/LepoWithdrawals.php`, `LepoWithdrawalPipeline.php`, v7.18.5+): The routes are `/api/v1/cards/issued/{card}/withdrawals`, `/estimate`, `/{withdrawal}`, `/{withdrawal}/confirm` and `/{withdrawal}/resend-code`. The feature is off until `CARD_WITHDRAWALS_ENABLED=true` and `LEPO_WITHDRAWAL_CHAIN_CODES` names a network. The server picks the destination. It is the user's newest Privy smart-account address on the network in `blockchain_addresses`, and it is copied onto the withdrawal row. A request body with `destination_address`, `address` or `to` is refused with `ERR_CARDS_036`. An address registered less than 24 hours ago is refused with `ERR_CARDS_045`. Lepo emails the user an 8-character code, which passes through the confirm call only and is never stored or logged. Each money step saves its idempotency key before the call and is never repeated after an unclear answer. Such a withdrawal stops in `needs_attention` for an operator (`cards:inspect-withdrawal`, `cards:resolve-withdrawal`). Risk surface: destination substitution, code interception or replay, a double unload under retries, a withdrawal running at the same time as a top-up.
- **Single balance ledger** (`app/Domain/Account/Ledger/`, v7.19.0+): `LedgerPostingService` is the only writer of custodial balances. One posting writes the stream events, the `account_balances` row, the history rows and a `ledger_postings` row with a unique reference in one transaction. `LEDGER_DIRECT_FUNDING_ENABLED` keeps the admin and API direct deposits closed outside local, testing and demo. `ledger:verify-balances` runs every day, and `ledger:align-balances` aligns old balances once at deploy. Risk surface: a retry that books twice, a reused reference with different amounts, any code path that still writes `account_balances` directly.
- **Mobile feature states and SSL pins** (v7.19.1+): `GET /api/v1/mobile/features` tells the app per user whether identity verification and bank transfers are `live`, `preview` or `hidden` (`FEATURE_IDENTITY_VERIFICATION`, `FEATURE_BANK_TRANSFERS`, `MOBILE_FEATURE_PREVIEW_USER_IDS`). `GET /api/v1/mobile/ssl-pins` serves the TLS pins as `{domain, pins, includeSubdomains, expiresAt}` from `MOBILE_SSL_PINS` and `MOBILE_SSL_PIN_DOMAIN`. Risk surface: a preview feature shown to the wrong user, pins that lock installed apps out after a certificate change.
- **HyperSwitch deposit webhook** (opt-in through `HYPERSWITCH_ENABLED`, off by default): `POST /api/webhooks/hyperswitch` credits a card deposit through `AccountCreditService` with the reference `credit:hyperswitch:{payment_id}`, so a repeated event books once. Risk surface: forged or replayed webhooks, a credit for an amount other than the stored intent.

### Cryptography
- **Hybrid encryption (experimental)**: The code combines an X25519 and Ed25519 classical layer with an unreviewed hash-based layer, and names them ML-KEM-768 and ML-DSA-65. It is not a FIPS 203 or FIPS 204 implementation and gives no post-quantum security today. The hash-based layer is built from values the public key or the X25519 secret already reveal, so security reduces to X25519 and Ed25519. Review `app/Domain/Security/Services/PostQuantum/` as custom cryptography.
- **Key rotation**: `QuantumSafeKeyRotationService` re-encrypts data when a hybrid key is rotated.
- **Zero-knowledge proofs**: Groth16/BN254 via snarkjs CLI, Circom circuits, trusted setup
- **ZK services**: Proof of Innocence, selective disclosure, ZK-KYC, delegated proofs
- **Merkle trees**: Railgun-compatible, Poseidon hashing
- **HSM integration**: Solana HSM signer for x402 payments
- **Key management**: Shamir secret sharing, shard distribution, key reconstruction
- **Webhook HMAC signatures**: SHA-256 with constant-time comparison (`hash_equals`)
- **Key material zeroing**: `sodium_memzero()` for sensitive data

### API Surface
- **REST API v1**: Primary API with Sanctum auth
- **REST API v2**: Next-gen API with `ensure.json` enforcement
- **BIAN-style API**: endpoints under `/api/bian/*` modelled on the Banking Industry Architecture Network (BIAN) service domains
- **GraphQL** (Lighthouse PHP): 43 domain schemas with query cost analysis and rate limiting
- **WebSocket**: Private broadcast channels with Sanctum auth
- **.well-known discovery endpoints**: `x402-configuration`, `mpp-configuration`, `ap2-configuration`, `agent.json`, `apple-app-site-association`, `assetlinks.json`
- **Swagger/OpenAPI**: L5-Swagger generated documentation at `/api/documentation`
- **Subdomain routing**: `api.*`, `x402.*`, `mpp.*` subdomains

### Infrastructure
- **Multi-tenant data isolation** via Stancl/Tenancy with team-based resolution
- **Redis Streams** event bus with DLQ + backpressure + schema registry
- **Queue job processing** via Laravel Horizon
- **Event sourcing**: Spatie v7.7+ with domain-specific tables and snapshots
- **CQRS**: Command/Query Bus in `app/Infrastructure/`
- **Structured logging** with request correlation IDs
- **Distributed tracing** middleware
- **Metrics collection** middleware
- **Circuit breaker pattern** in EthRpcClient

### Compliance & Fraud
- **AML screening** service
- **KYC/Enhanced KYC** with biometric verification and Ondato integration
- **Enhanced Due Diligence** service
- **Transaction monitoring** service
- **Suspicious Activity Reports** (SAR)
- **Regulatory reporting** service
- **GDPR data export** (encrypted)
- **Fraud detection**: ML-based, rule engine, behavioral analysis, device fingerprinting, geo-analysis, anomaly detection
- **Compliance case management** with DB transactions

---

## Out of Scope
- Third-party service internals (Stripe, Rain, Circle, Coinbase, Marqeta, Ondato, Bridge.xyz, Privy, Pimlico, Helius, Alchemy, Lepo Finance and FinCard APIs)
- Mobile app (separate repository)
- CDN/WAF configuration
- Physical security
- Social engineering
- Network-level attacks (DDoS at infrastructure layer)
- Circom circuit cryptographic soundness (requires specialized ZK audit)

---

## Known Security Controls

### Middleware Stack (59 middleware classes in `app/Http/Middleware/`)
| Control | Implementation |
|---------|---------------|
| Security headers | `SecurityHeaders` — CSP, HSTS (preload), X-Frame-Options DENY, X-Content-Type-Options, Permissions-Policy |
| CSRF protection | `VerifyCsrfToken` on all web routes |
| CORS | `HandleCors` prepended globally |
| API rate limiting | `ApiRateLimitMiddleware` (per-route configurable) |
| Transaction rate limiting | `TransactionRateLimitMiddleware` |
| Method scope enforcement | `EnforceMethodScope` — maps HTTP method to token ability |
| IP blocking | `IpBlocking` + `CheckBlockedIp` on API group |
| Idempotency | `IdempotencyMiddleware` with atomic locking |
| Webhook validation | `ValidateWebhookSignature` — HMAC with timestamp tolerance |
| GraphQL cost analysis | `GraphQLQueryCostMiddleware` — max cost 500, depth penalty |
| GraphQL rate limiting | `GraphQLRateLimitMiddleware` |
| Tenant isolation | `InitializeTenancyByTeam` with membership verification + audit logging |
| Data residency | `DataResidencyMiddleware` |
| 2FA for admin | `RequireTwoFactorForAdmin` |
| Token expiration | `CheckTokenExpiration` |
| JSON enforcement | `EnsureJsonRequest` on v2 API |
| Structured logging | `StructuredLoggingMiddleware` on all API routes |
| Distributed tracing | `TracingMiddleware` on all API routes |

### Cryptographic Controls
- `hash_equals()` used for all signature comparisons (constant-time)
- `random_bytes()` for nonce/token generation
- `hash_hmac()` with config-based secrets for webhook signatures
- `sodium_memzero()` for sensitive key material
- Encrypted model casts for sensitive fields (`encrypted:array`)
- Timestamp tolerance on webhook signatures (5-minute window)
- Experimental hybrid encryption with AAD (classical security only)

### Application Security
- No `dd()` or `dump()` calls in production code
- No `env()` calls outside config files
- Event sourcing provides full audit trail
- DB transactions with `lockForUpdate()` for financial mutations
- Demo mode checks (`app()->environment('production')`) on sensitive services
- Plugin security scanner (`PluginSecurityScanner`) checks for raw SQL patterns

---

## Test Accounts
- Demo data with demo users: `php artisan demo:populate` (creates `demo.user@gcu.global` and the other demo personas, password `demo123`). `php artisan migrate --seed` does not create demo users.
- Single user: `php artisan user:create`
- Admin user: `php artisan user:create --admin`
- Promote/demote: `php artisan user:promote` / `php artisan user:demote`
- Test environment: `APP_ENV=demo` with `SHOW_PROMO_PAGES=true`
- Demo SMS setup: `php artisan sms:setup-demo`
- App review accounts (operator only): `php artisan account:provision-reviewer --email=... --operator-email=...`

---

## Automated Scan Results

These results were recorded when the scope was prepared. They were not run again for v7.18.0 to v7.19.2, so the auditor should repeat them.

### Dependency Vulnerabilities
```
composer audit: No security vulnerability advisories found.
```
**Result**: PASS — Zero known CVEs in Composer dependencies.

### env() Usage Outside Config
```
grep -rn "env(" app/ --include="*.php" | grep -v "config/" | grep -v "environment(": No matches
```
**Result**: PASS — All environment variable access goes through `config()`, safe for `config:cache`.

### Debug Functions in Production Code
```
grep -rn "\bdd(\|\bdump(" app/ --include="*.php": No matches
```
**Result**: PASS — No debug dump functions in application code.

### Raw SQL Usage (Potential Injection Vectors)
```
grep -rn "DB::raw|whereRaw|selectRaw|havingRaw" app/ --include="*.php": 25+ matches
```
**Result**: REVIEW NEEDED — Found raw SQL in:
- `Console/Commands/DomainStatusCommand.php` — `DB::raw('COUNT(*)')` (static, no user input)
- `Console/Commands/CreateSnapshot.php` — `DB::raw('COUNT(*)')` (static aggregation)
- `Console/Commands/RunLoadTests.php` — `DB::raw('SUM(...)')` (test tooling)
- `Console/Commands/EventCompactCommand.php` — `havingRaw('count(*) > ?', [$keepLatest])` (parameterized)
- `Http/Controllers/ExchangeRateViewController.php` — `DB::raw('COUNT/AVG/MAX')` (static aggregation)
- `Domain/VirtualsAgent/Services/AgdpReportingService.php` — `DB::raw('COALESCE/SUM/COUNT')` (static)
- `Http/Controllers/Api/WorkflowMonitoringController.php` — `selectRaw`, `whereRaw` with parameterized values
- `Infrastructure/Plugins/PluginSecurityScanner.php` — Pattern for detecting raw SQL (meta, not execution)

**Assessment**: All raw SQL uses static aggregate functions or parameterized bindings. No user-controlled input concatenated into raw queries. Low risk but should be verified during pentest.

### Mass Assignment Protection
```
Models without $fillable or $guarded: 31 files
```
**Result**: REVIEW NEEDED — 31 models lack explicit `$fillable` or `$guarded`:
- **Event sourcing models** (14): `*Event.php`, `*Snapshot.php` — These are internal event store tables, typically not exposed to user input via controllers. Low risk.
- **Banking models** (7): `BankTransfer`, `BankTransaction`, `BankCapabilities`, `BankConnection`, `BankAccount`, `BankStatement`, `BankBalance` — Should be verified that these are populated only from validated/trusted sources.
- **Financial models** (6): `Transfer`, `Ledger`, `PaymentWithdrawal`, `PaymentDeposit` — Critical models that handle financial data.
- **Core models** (4): `Role`, `Tenant`, `Membership`, `TestTransaction` — `Role`/`Tenant`/`Membership` managed by Jetstream/Tenancy packages.

**Assessment**: Event sourcing models are low risk (internal). Banking and financial models warrant verification that all create/update paths use validated data.

### Unescaped Blade Output
```
{!! ... !!} usage: 37 occurrences across 22 blade files
```
**Result**: REVIEW NEEDED — Unescaped output found in:
- SEO/schema markup (`seo.blade.php`, `seo-schema.blade.php`) — JSON-LD, typically safe
- Blog content (`blog/show.blade.php`, `blog/index.blade.php`) — Potential XSS if content is user-generated
- Form components (`input.blade.php`, `checkbox.blade.php`) — HTML attributes
- Swagger UI (`l5-swagger/index.blade.php`) — Vendor template
- Code blocks (`code-block.blade.php`) — Pre-formatted code display
- Static content pages (`terms.blade.php`, `policy.blade.php`)
- Fraud alerts (`fraud/alerts/index.blade.php` — 4 occurrences) — Should verify data source

---

## Priority Areas for Penetration Testing

### P0 — Critical
1. **Cross-tenant data leakage**: Verify `InitializeTenancyByTeam` membership checks cannot be bypassed. Test switching teams via API manipulation. Verify tenant-scoped queries in all 61 domain modules.
2. **Payment amount manipulation**: Test x402/MPP payment flows for amount tampering between quote and settlement. Verify JIT funding balance check + hold creation atomicity.
3. **JIT funding race conditions**: Test concurrent authorization requests for the same card/balance. Verify balance check and hold creation are atomic. `JitFundingService` now takes a `lockForUpdate()` row lock on the funding account for live issuers, so test that the lock covers every path.
4. **Webhook replay attacks**: Verify timestamp tolerance enforcement across all inbound webhook providers (Stripe, Coinbase, Paysera, Santander, Open Banking, Marqeta, Bridge, Lepo, FinCard, Apple, Google Play, HyperSwitch, Helius and Alchemy). Test replay with valid signatures but expired timestamps.

### P1 — High
5. **GraphQL injection/DoS**: Test nested query attacks against cost estimator bypass. Verify batch query limits. Test introspection access in production.
6. **Hybrid encryption key material exposure**: Verify `sodium_memzero()` is called on all key material paths. Test key rotation re-encryption for data leakage.
6a. **Custom cryptography in `PostQuantum/`**: Confirm that `MlKemService`, `MlDsaService` and `HybridEncryptionService` add nothing beyond X25519 and Ed25519, and that no caller relies on them for post-quantum protection.
7. **ZK proof forgery**: Test proof verification with malformed inputs. Verify circuit constraint enforcement. Test delegated proof service authorization.
8. **Cross-chain bridge manipulation**: Test bridge quote manipulation between quote and execution. Verify transaction tracking for double-spend scenarios.
9. **Agent DID spoofing**: Test DID authentication bypass. Verify agent capability enforcement across all agent protocol endpoints.

### P2 — Medium
10. **API scope escalation**: Test `EnforceMethodScope` bypass via HTTP method override headers. Verify TransientToken handling in production.
11. **Partner auth bypass**: Test BaaS partner authentication middleware for credential stuffing.
12. **Idempotency key abuse**: Test cache poisoning via idempotency keys. Verify lock contention handling under load.
13. **Event sourcing integrity**: Test for event store tampering. Verify snapshot consistency with event replay.
14. **Unescaped Blade output**: Verify blog content and fraud alert XSS vectors with user-controlled data.

### P3 — Low
15. **Raw SQL review**: Verify all `DB::raw` / `selectRaw` / `whereRaw` uses remain free from injection.
16. **Mass assignment on banking models**: Verify all model creation paths use validated data only.
17. **CSP bypass**: Test Content Security Policy effectiveness, especially `unsafe-inline` on script-src.
18. **Demo mode security**: Verify demo environment cannot be activated in production.

### P1 — High (New Domains)
19. **ISO 20022 XXE**: Test XML parsing in ISO 20022 parser for XXE injection via crafted message payloads.
20. **Open Banking consent scope**: Verify PSD2 consent scope cannot be widened post-issuance. Test PKCE state parameter handling.
21. **ISO 8583 bitmap overflow**: Test oversized bitmap fields for buffer overflow or field confusion in MessageCodec.
22. **ACH routing validation**: Verify NACHA routing numbers are validated before ACH file submission. Test duplicate prevention.

### P2 — Medium (New Domains)
23. **Ledger double-entry bypass**: Verify `LedgerService::post()` invariant cannot be bypassed via concurrent posts or driver swap.
24. **MFI vault imbalance**: Verify teller vault cash-in/cash-out prevents negative balance via race conditions.
25. **ILP packet relay trust**: Verify Interledger connector only routes to trusted next-hop connectors.
26. **TigerBeetle fallback**: Verify graceful fallback to Eloquent driver on TigerBeetle unreachability doesn't lose entries.

### P0 — Critical (Post-v7.10 Surfaces)
27. **Apple JWS bypass gate**: Verify `APPLE_JWS_VERIFICATION_BYPASS=true` truly cannot enable the bypass in production (env override paths, config cache, `app()->environment()` spoofing). With the bypass live, any authenticated user forges a Pro subscription.
28. **Bridge webhook forgery**: Attempt to land a forged `virtual_account.activity`/`transfer.*` payload — test the asymmetric `v0` verification (timestamp tolerance, RSA padding), the legacy HMAC fallback auto-detection, and the empty-credentials passthrough (must fail closed in production).
29. **MCP spending-limit bypass**: Drive payment-class MCP tools past `MCP_DEFAULT_DAILY_LIMIT_MINOR` (concurrent calls, uncounted tools like `exchange.trade`, limit-counter cache eviction). Verify limits bind per-user, not per-client.

### P1 — High (Post-v7.10 Surfaces)
30. **Privy JWT bridge**: Test `POST /api/v1/auth/privy-login` with forged/alg-confused JWTs, stale/poisoned JWKS cache entries, and cross-app tokens (`aud` mismatch). Verify the `PrivyAccountLinker` lookup cannot be steered into another user's account: a different Privy identity must get 409, and linking an account whose email was never verified must end every earlier way into it.
31. **Sponsorship abuse**: Script sends to exhaust the Pimlico paymaster / Solana sponsor SOL — verify the per-user (30/day) and global (5000/day) caps hold under concurrency, and that a cache flush mid-day doesn't open an unbounded window.
32. **MCP DCR + scope escalation**: Register rogue clients at `/oauth/register` (redirect-URI tricks, registration flooding), then attempt scope escalation across the snake_case scope set and tool-catalog kill-switch bypass.
33. **IAP receipt replay / binding bypass**: Replay a valid receipt against a second Zelta account (absent `appAccountToken` is accepted) and probe the ERR_SUB_002 conflict matrix for paths that grant entitlements.
34. **Bridge dev-fee tampering**: Attempt to zero `developer_fee_bps` without a legitimate Pro subscription (forged `SubscriptionTierChanged`, direct PATCH paths, `bridge:sync-dev-fee` misuse).

### P2 — Medium (Post-v7.10 Surfaces)
35. **Wallet prepare/submit integrity**: Substitute signatures/intents across users at `POST /api/v1/wallet/transactions/submit`; replay `Idempotency-Key` headers; verify a `pending` record cannot be submitted twice or by a different user.
36. **MCP tool catalog confusion**: Verify disabled tools (`MCP_TOOL_*=false`) are absent from `tools/list` AND rejected at call time; test `requires_user` tools without a resolved user.

### P0 — Critical (v7.16.0 to v7.18.1 Surfaces)
37. **Card top-up double spend**: Run concurrent workers and forced retries against the top-up pipeline. Verify that a conversion or a load call is never sent twice, and that an unclear result stops for an operator instead of retrying.
38. **3-D Secure code exposure**: Try to read another user's code through `GET /api/v1/cards/issued/{card}/3ds/code`. Check that the code never appears in logs, queued payloads, push messages, WebSocket events or the database.

### P1 — High (v7.16.0 to v7.18.1 Surfaces)
39. **Lepo webhook replay and forgery**: Replay a valid signed webhook and send unsigned ones. Verify that unsigned webhooks are rejected outside local and testing, and that replays cannot change card or top-up state twice.
40. **RAILGUN RPC proxy**: Reuse a signed URL after its lifetime, call methods outside the whitelist (including inside a batch), and look for the upstream key in errors and logs.
41. **Custodial privacy endpoints in production**: Verify every custodial privacy route returns `501` in production, including routes added later.

### P2 — Medium (v7.16.0 to v7.18.1 Surfaces)
42. **Wallet send settlement**: Force timeouts and server errors on submit. Verify the send stays `submitted`, a parallel submit gets `409 SUBMIT_IN_PROGRESS`, and the record never shows failed for a transaction that lands.
43. **MCP consent spending limit**: Post a limit that the consent screen does not offer, approve the same client again and refresh the token. Verify an unknown value falls back to the configured default and the spent amount in the current window does not reset.
44. **Asset transfer and conversion amounts**: Convert between assets with different precisions, retry a conversion and send concurrent transfers from one balance. Verify the amounts are rescaled correctly, nothing is booked twice and no balance goes below zero.

### P0 — Critical (v7.18.2 to v7.19.2 Surfaces)
45. **Card withdrawal destination substitution and code replay**: Try to name a destination in the start request, register a new address and withdraw at once, and replay or reuse the emailed code. Verify the money only ever goes to the address copied onto the row at the start.

### P1 — High (v7.18.2 to v7.19.2 Surfaces)
46. **Ledger posting under retry**: Retry money jobs and send concurrent requests. Verify a reference books once, a reused reference with different amounts is refused, and no path writes `account_balances` outside `LedgerPostingService`.

*Document Version: 7.19.2*
*Created: January 11, 2026*
*Updated: April 4, 2026 (v7.9.0 Solana Balances, Helius Webhooks & SEO Overhaul)*
*Updated: June 11, 2026 (v7.15.0 — post-v7.10 surfaces: MCP server, non-custodial wallet send, IAP verify, Bridge ramp)*
*Updated: November 23, 2026 (v7.18.0 — RAILGUN support endpoints, Lepo card layer, card top-ups, 3-D Secure codes, wallet send outcome handling)*
*Updated: November 24, 2026 (v7.18.1 — MCP consent spending limit, asset transfer and conversion money path)*
*Updated: November 30, 2026 (v7.19.2 — card withdrawals, single balance ledger, mobile feature and SSL pin endpoints, HyperSwitch webhook, hybrid encryption wording)*
