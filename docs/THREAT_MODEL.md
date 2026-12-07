# Threat Model — FinAegis/Zelta v7.19.2

**Methodology**: STRIDE (Spoofing, Tampering, Repudiation, Information Disclosure, Denial of Service, Elevation of Privilege)
**Prepared**: 2026-03-28
**Updated**: 2026-06-11 (v7.15.0 — added flows 6–9: public MCP server, non-custodial wallet send, IAP verify, Bridge.xyz ramp)
**Updated**: 2026-11-23 (v7.18.0 — marked the fixed findings in flows 1–5, updated flows 4 and 7, added flow 10 for virtual cards)
**Updated**: 2026-11-24 (v7.18.1 — updated flow 6 for the spending limit that the MCP consent screen now saves)
**Updated**: 2026-11-30 (v7.19.2 — added flow 11 for card withdrawals and a note on the single balance ledger)
**Scope**: Top 10 critical data flows (flows 1–5 original; 6–9 added for the post-v7.10 surfaces; 10 added for the v7.18.0 card pilot; 11 added for card withdrawals)

This is a working threat model, not a certification or an audit opinion. Each **Gap** line records what the analysis found when the flow was written. All 15 findings in flows 1 to 5 were fixed by v7.8.0 (2026-03-31), and a **Status** line under each of those gaps says how. The fix table is in `docs/VERSION_ROADMAP.md` under "Version 7.6.0 — Security Hardening". The gaps in flows 6 to 10 are open items to verify.

Flows 1 and 3 cover modules that the Zelta production site does not run, and so do parts of flow 5, such as the Open Banking and bank webhooks. Production keeps Banking, CrossChain, DeFi, OpenBanking and the other reference modules in `MODULES_DISABLED`, and its card issuer adapter is `CARD_ISSUER=demo`. The flows stay in this model because anyone can deploy the open-source platform with those modules switched on.

---

## 1. Payment Authorization (JIT Funding)

**Flow**: Card network sends authorization request -> `JitFundingService` -> balance check -> spend limit check -> hold creation -> approve/decline response. Latency budget: 2000ms.

**Entry points**: Card issuer webhook endpoint (Marqeta/Rain adapter), internal API calls.

### Spoofing
- **Risk**: Attacker impersonates card issuer by sending fake authorization requests.
- **Mitigation**: `ValidateWebhookSignature` middleware validates Marqeta webhooks via Basic Auth + optional HMAC-SHA256. Stripe-style timestamp tolerance (5 minutes) prevents delayed replays. All validation uses `hash_equals()` for constant-time comparison.
- **Gap**: Marqeta HMAC signature is optional (`if ($secret !== null && $secret !== '' && $signature !== null)`). If HMAC secret is not configured, Basic Auth alone protects the endpoint. Recommend making HMAC mandatory in production.
- **Status**: Mitigated by v7.8.0 (finding 15). Production now logs a warning at boot and the health check reports the missing secret. HMAC is still not mandatory.

### Tampering
- **Risk**: Modification of authorization amount between balance check and hold creation. Amount field manipulation in transit.
- **Mitigation**: `AuthorizationRequest` is a value object with immutable properties. Amount is passed through as `getAmountDecimal()`. Card token is validated against issuer records.
- **Gap**: Balance check and hold creation are not wrapped in a database transaction with `lockForUpdate()`. Under concurrent requests for the same card/user, a TOCTOU race condition could approve two authorizations against the same balance. This is the highest-severity finding in this flow.
- **Status**: Fixed in v7.1.1 (finding 1). For live issuers `JitFundingService` takes a `lockForUpdate()` row lock on the funding account, and checks the spend limit and creates the hold while the lock is held.

### Repudiation
- **Risk**: Disputed transactions without audit trail.
- **Mitigation**: All authorization decisions (approved/declined) dispatch domain events (`AuthorizationApproved`, `AuthorizationDeclined`). Structured logging captures authorization_id, amount, merchant, latency. Event sourcing provides immutable audit trail.
- **Gap**: None identified. Event sourcing and structured logging provide comprehensive non-repudiation.

### Information Disclosure
- **Risk**: Leakage of card tokens, user balances, or hold IDs in logs or error responses.
- **Mitigation**: Log entries include authorization_id and hold_id but not raw card numbers. Error responses return generic decline reasons without internal state. `JitFundingService` catches exceptions and returns 0.0 balance on failure (fail-closed).
- **Gap**: `card.metadata['user_id']` is accessed without null-safe operator — if metadata is malformed, the empty string fallback propagates silently. Not a direct disclosure risk but could mask issues.

### Denial of Service
- **Risk**: Flood of authorization requests exhausting balance lookup or hold creation capacity, causing legitimate transactions to time out beyond 2000ms budget.
- **Mitigation**: `ApiRateLimitMiddleware` on webhook routes. Card issuer IP allowlisting can be configured via `IpBlocking` middleware. Metrics tracking via `MetricsService` enables alerting on latency spikes.
- **Gap**: No per-card-token rate limiting. A compromised card could generate unlimited authorization requests. Consider implementing card-level throttling.
- **Status**: Fixed by v7.8.0 (finding 9). Authorization requests are rate limited per card token with `RateLimiter::attempt()` (10 per minute by default).

### Elevation of Privilege
- **Risk**: Bypassing spend limits or using another user's balance for authorization.
- **Mitigation**: `SpendLimitEnforcementService.checkLimit()` validates per-card-token limits before approval. Balance is looked up by `user_uuid` from the card's metadata, not from the request payload.
- **Gap**: The `user_id` used for balance lookup comes from `$card->metadata['user_id']`. If card metadata can be tampered at the issuer level, an attacker could reference another user's balance. This trust boundary should be documented.

---

## 2. Cross-Tenant Isolation

**Flow**: Authenticated user -> `InitializeTenancyByTeam` middleware -> team membership verification -> tenant context initialization -> tenant-scoped data access throughout request lifecycle. Terminated after response.

**Entry points**: All API routes behind `auth:sanctum` + `tenant` middleware, GraphQL endpoint, WebSocket channels.

### Spoofing
- **Risk**: User spoofs team membership to access another tenant's data.
- **Mitigation**: `InitializeTenancyByTeam` explicitly verifies team ownership (`ownsTeam()`) and membership (`belongsToTeam()`) before initializing tenant context. Uses Laravel Jetstream's relationship checks backed by `team_user` pivot table.
- **Gap**: The middleware allows pass-through for unauthenticated users (`if (!$user) return $next($request)`). Routes behind this middleware must also require `auth:sanctum` — if middleware ordering is incorrect, unauthenticated requests could bypass tenant checks.

### Tampering
- **Risk**: Manipulating the `currentTeam` relationship to switch tenant context mid-session.
- **Mitigation**: `currentTeam` is resolved from the user's `current_team_id` column, which requires an API call to switch. The middleware runs on every request, re-verifying membership. Tenant context is terminated in `terminate()` after each response.
- **Gap**: If `current_team_id` can be mass-assigned on the User model, an attacker could update it via profile update endpoints. Verify that `current_team_id` is not in `$fillable` or is protected by Jetstream's team switching logic.

### Repudiation
- **Risk**: Cross-tenant actions performed without attribution.
- **Mitigation**: `logTenancyEvent()` logs all tenancy events with user_id, team_id, IP, user_agent, and full URL. Unauthorized access attempts are logged at WARNING level. Rate-limited events are also logged.
- **Gap**: None identified. Comprehensive audit logging is in place.

### Information Disclosure
- **Risk**: Data from one tenant leaking into another tenant's queries due to missing tenant scope.
- **Mitigation**: Stancl/Tenancy provides database-level isolation (separate databases or scoped queries). `UsesTenantConnection` trait forces models to use tenant-scoped database connections.
- **Gap**: All 61 domain modules must correctly use tenant-scoped connections. Any model that accidentally uses the central database connection could leak cross-tenant data. This should be verified systematically during the audit — query all domain models for `UsesTenantConnection` trait usage versus direct `Model` extension.

### Denial of Service
- **Risk**: Excessive tenant lookup requests causing database pressure or cache exhaustion.
- **Mitigation**: Per-user rate limiting: 60 attempts per minute on tenant lookups with `RateLimiter::tooManyAttempts()`. Returns 429 when exceeded.
- **Gap**: The rate limit key is `tenant_lookup:{user_id}`. This is per-user, not per-IP, so it requires authentication first. Unauthenticated flood attempts would not be rate-limited by this middleware (but would be caught by `IpBlocking` in the API middleware group).

### Elevation of Privilege
- **Risk**: Regular user accessing admin-only features within a tenant, or team member accessing data beyond their team role.
- **Mitigation**: Admin endpoints use `require.2fa.admin` middleware. Team roles are enforced by Jetstream. The tenant middleware only checks membership, not role — role enforcement happens at the controller/policy level.
- **Gap**: The `$allowWithoutTenant` static flag defaults to `false` but is publicly writable. If any code sets this to `true`, the security check is globally bypassed for all subsequent requests in that process. This should be made private or enforced via config.
- **Status**: Fixed by v7.8.0 (finding 7). `$allowWithoutTenant` is now a private static property with a controlled setter that writes an audit log entry.

---

## 3. Cross-Chain Bridge Initiation

**Flow**: User requests bridge quote -> `BridgeOrchestratorService` queries adapters (Wormhole, Circle CCTP) -> user selects quote -> `initiateBridge()` validates quote expiry -> adapter executes bridge -> `BridgeTransactionInitiated` event -> `BridgeTransactionTracker` monitors completion.

**Entry points**: REST API cross-chain endpoints, GraphQL crosschain schema.

### Spoofing
- **Risk**: Attacker submits bridge request with spoofed sender/recipient addresses.
- **Mitigation**: `auth:sanctum` required on all cross-chain endpoints. Sender address should be verified against user's registered wallet addresses.
- **Gap**: `initiateBridge()` accepts `senderAddress` and `recipientAddress` as plain strings. There is no on-chain ownership verification that the `senderAddress` belongs to the authenticated user. An attacker could initiate a bridge from someone else's address if they know the address (which are public on-chain). The adapter layer must enforce ownership.
- **Status**: Fixed by v7.8.0 (finding 10). The sender address is checked against the user's `BlockchainAddress` rows before the bridge runs.

### Tampering
- **Risk**: Quote manipulation between quote retrieval and bridge initiation — changing amount, fee, or destination chain.
- **Mitigation**: `BridgeQuote` is a value object. Quote expiry is checked via `$quote->isExpired()` before initiation. Quote ID ties the execution to the original quote parameters.
- **Gap**: The quote object is reconstructed from the client's request, not fetched from a server-side cache by quote ID. If the client sends a modified quote object, the adapter might accept tampered parameters. Quotes should be stored server-side and referenced by ID only.
- **Status**: Fixed by v7.8.0 (finding 3). Quotes are cached on the server for 60 seconds, and the client sends only the `quote_id`.

### Repudiation
- **Risk**: Disputed bridge transactions (funds stuck in limbo between chains).
- **Mitigation**: `BridgeTransactionInitiated`, `BridgeTransactionCompleted`, and `BridgeTransactionFailed` events are dispatched. Transaction ID is logged with full details (provider, chains, token, amount, addresses). `BridgeTransactionTracker` monitors status.
- **Gap**: None identified for logging. However, the recovery process for failed bridges (funds locked on source chain but not released on destination) should be documented as a manual procedure for the security team.

### Information Disclosure
- **Risk**: Leakage of private keys, bridge adapter credentials, or internal RPC endpoints.
- **Mitigation**: Adapter credentials stored in config (not in code). Logs include transaction details but not private keys. `EthRpcClient` uses circuit breaker pattern, which does not leak RPC URLs in error responses.
- **Gap**: Bridge quote responses may include internal adapter details (provider names, fee structures) that could aid an attacker in selecting more favorable manipulation vectors.

### Denial of Service
- **Risk**: Flooding the bridge quote endpoint to exhaust adapter rate limits, causing legitimate bridge requests to fail.
- **Mitigation**: `ApiRateLimitMiddleware` on API routes. Each adapter is queried in sequence with try-catch (failed adapters are skipped).
- **Gap**: No per-user bridge operation throttling. An attacker could exhaust Wormhole/CCTP API rate limits for all users by requesting many quotes. Consider per-user bridge operation rate limiting.

### Elevation of Privilege
- **Risk**: Unauthorized bridge initiation or manipulation of bridge parameters to redirect funds.
- **Mitigation**: Authentication required. Bridge amount comes from the quote, which was computed by the adapter.
- **Gap**: No separate authorization check verifying the user has permission to bridge the requested amount. Spend limits apply to cards but not to bridge operations. Consider implementing bridge-specific value limits.
- **Status**: Fixed by v7.8.0 (finding 14). Bridge operations have configurable per-transaction and daily limits with atomic counters.

---

## 4. ZK Proof Generation and Verification

**Flow**: Client submits private/public inputs -> `SnarkjsProverService` resolves circuit -> writes inputs to temp file -> runs snarkjs CLI as subprocess -> reads proof/public signals -> verifies proof -> returns `ZkProof` value object. Also: `OnChainVerifierService` for Solidity verification, `ZkKycService` for privacy-preserving KYC.

**Entry points**: Privacy API endpoints, GraphQL privacy schema, internal service calls.

**Update for RAILGUN Phase 3**: RAILGUN privacy is non-custodial. The device generates its own RAILGUN proofs. Phase 3 removed the custodial privacy endpoints (`shield`, `unshield`, `transfer`, `viewing-key`, `proof-of-innocence` with its verify route, and every `delegated-proof` route), the bridge client and the server-side seed. Those routes now answer `404`. The `railgun_wallets` table no longer has a seed column. Since v7.16.0 the backend also serves `POST /api/v1/privacy/wallet/register`, `GET /api/v1/privacy/engine-config` and a signed-URL RPC proxy at `POST /api/v1/privacy/rpc/{network}`. The proxy keeps the provider key on the server and only passes read methods and `eth_sendRawTransaction`.

### Spoofing
- **Risk**: Attacker submits proof generation request impersonating another user to generate proofs for their data.
- **Mitigation**: `auth:sanctum` on privacy endpoints. Private inputs should be derived from authenticated user's data, not from request payload.
- **Gap**: The `generateProof()` method accepts `$privateInputs` and `$publicInputs` as generic arrays. If private inputs are passed directly from the HTTP request, an attacker could forge proofs for arbitrary data. Verify that private inputs are server-derived, not client-supplied.

### Tampering
- **Risk**: Manipulation of circuit files or trusted setup parameters (toxic waste) to create a backdoor allowing proof forgery.
- **Mitigation**: `TrustedSetupService` manages ceremony. Circuit files stored in `storage/app/circuits/`. `validateCircuitFiles()` checks file existence. `SrsManifestService` tracks circuit manifest integrity.
- **Gap**: Circuit files on the filesystem could be tampered if storage is compromised. Consider adding hash verification of circuit files (zkey, wasm, vkey) against a known-good manifest before each proof generation. The current `validateCircuitFiles()` checks existence only, not integrity.
- **Status**: Fixed by v7.8.0 (finding 13). Circuit files are checked against a SHA-256 manifest, and `php artisan zk:verify-circuits` runs the check on demand.

### Repudiation
- **Risk**: Denial of having generated a specific proof, or claiming a valid proof was not accepted.
- **Mitigation**: Proof generation is logged with circuit name, constraint count, and timing. `ZkProof` value objects include proof ID, type, and metadata.
- **Gap**: Proofs should be stored with cryptographic binding to the generating user. Currently, the proof object does not include a user identifier or timestamp signature.

### Information Disclosure
- **Risk**: Leakage of private inputs (the entire purpose of ZK proofs is to keep these secret).
- **Mitigation**: Private inputs are written to temporary JSON files, used for proof generation, then presumably cleaned up. Proof of Innocence service uses `random_bytes()` for nonces.
- **Gap**: Temporary files containing private inputs (`input.json`) must be securely deleted after proof generation. Verify that `SnarkjsProverService` cleans up temp files in a `finally` block. If the snarkjs process crashes, temp files with private inputs may persist on disk. Use `tmpfile()` or secure deletion.
- **Status**: Fixed by v7.8.0 (finding 4). The prover deletes its temporary files in a `try`/`finally` block.

### Denial of Service
- **Risk**: Proof generation is CPU-intensive (snarkjs runs as subprocess with 120-second timeout). An attacker could exhaust server resources by requesting many proofs simultaneously.
- **Mitigation**: Configurable timeout via `privacy.zk.snarkjs_timeout_seconds` (default 120s). Symfony Process is used for subprocess management.
- **Gap**: No concurrency limit on proof generation. Each proof spawns a Node.js subprocess. Without a semaphore or queue-based throttling, parallel requests could exhaust CPU/memory. Consider routing proof generation through a dedicated queue with bounded workers.
- **Status**: Fixed by v7.8.0 (finding 6). Proof generation runs behind a counting semaphore built on `Cache::lock()`, with three slots by default.

### Elevation of Privilege
- **Risk**: Using proof generation to execute arbitrary commands via the snarkjs CLI.
- **Mitigation**: Circuit names are resolved through `$circuitMapping` config, not from user input. The snarkjs binary path is config-driven.
- **Gap**: If `$circuitMapping` or `$circuitDirectory` contain user-influenced values, path traversal could lead to arbitrary file read/write via the snarkjs process. Verify that circuit resolution is strictly config-based with no user input in file paths.

---

## 5. Webhook Processing (Outbound and Inbound)

**Flow (Outbound)**: Domain event -> `WebhookService::dispatch()` -> find active webhooks -> create `WebhookDelivery` record -> queue `ProcessWebhookDelivery` job -> HTTP POST with HMAC signature -> retry on failure (exponential backoff: 1m, 5m, 15m) -> mark delivered/failed.

**Flow (Inbound)**: External service sends webhook -> `ValidateWebhookSignature` middleware -> provider-specific validation (Stripe, Coinbase, Paysera, Santander, Open Banking, Marqeta) -> controller processes payload.

**Entry points**: Inbound webhook routes (6+ providers), outbound delivery to customer-configured URLs.

### Spoofing
- **Risk (Inbound)**: Attacker sends fake webhooks impersonating Stripe/Coinbase/etc. to trigger unauthorized actions (fake payment confirmations, fake card events).
- **Mitigation**: Provider-specific signature validation. Stripe: timestamp + HMAC-SHA256 with `v1` signature. Coinbase: HMAC-SHA256 on payload. Santander: timestamp + HMAC-SHA512. Marqeta: Basic Auth + optional HMAC. All use `hash_equals()`.
- **Gap**: Open Banking webhook validation uses session-based `state` parameter comparison (`session('openbanking_state')`). This is fragile — sessions may expire between redirect and callback, and session fixation attacks could bypass this. Recommend switching to a database-persisted state with expiry.
- **Status**: Fixed by v7.8.0 (finding 5). The state is now a single-use nonce in the cache with a 10-minute lifetime, read with `Cache::pull()`.

- **Risk (Outbound)**: Customer configures webhook URL pointing to internal services (SSRF via webhook delivery).
- **Mitigation**: `Http::withHeaders()->timeout($webhook->timeout_seconds)->post($webhook->url, ...)` — standard Laravel HTTP client.
- **Gap**: No URL validation against internal/private IP ranges. A customer could set `webhook.url` to `http://169.254.169.254/` (AWS metadata), `http://localhost:6379/` (Redis), or internal service endpoints. This is a critical SSRF vector. Implement URL allowlisting or block private IP ranges.
- **Status**: Fixed in v7.1.1 (finding 2). Outbound webhook URLs are validated against private and internal IP ranges.

### Tampering
- **Risk (Inbound)**: Modification of webhook payload in transit to change payment amounts or transaction status.
- **Mitigation**: HMAC signatures cover the entire payload body. Timestamp tolerance (5 minutes) prevents replay of old payloads. Signatures are validated before any business logic processes the payload.
- **Gap**: Coinbase and Paysera signatures do not include a timestamp component — they sign only the payload. A captured valid signature+payload pair can be replayed indefinitely. Implement per-provider replay protection using delivery ID tracking.
- **Status**: Fixed by v7.8.0 (finding 8). Coinbase and Paysera deliveries are deduplicated by delivery ID in the cache for 24 hours.

- **Risk (Outbound)**: Man-in-the-middle modification of outbound webhook delivery.
- **Mitigation**: `X-Webhook-Signature` header generated via `WebhookService::generateSignature()` using the webhook's secret. Customers can verify signatures on their end.
- **Gap**: No enforcement that webhook URLs use HTTPS. Outbound webhooks over HTTP would expose payload and signature in transit. Enforce HTTPS-only webhook URLs.
- **Status**: Fixed by v7.8.0 (finding 11). Production only accepts HTTPS webhook URLs.

### Repudiation
- **Risk**: Disputes over whether a webhook was delivered or what it contained.
- **Mitigation**: `WebhookDelivery` model records event_type, payload, status, status_code, response_body, response_headers, duration_ms, and attempt_number. Delivery lifecycle: pending -> delivered/failed. Structured logging at INFO/ERROR level.
- **Gap**: None identified. The delivery record system provides comprehensive non-repudiation.

### Information Disclosure
- **Risk (Outbound)**: Webhook payloads may contain sensitive financial data sent to customer-controlled URLs over insecure channels.
- **Mitigation**: Webhook secret enables customers to verify authenticity. `User-Agent` header identifies the service.
- **Gap**: Payload construction in `WebhookService::dispatch()` uses `array_merge($payload, ...)` without filtering sensitive fields. If upstream services include PII, card numbers, or internal IDs in the payload, these are forwarded to the webhook URL. Implement a payload sanitization layer.
- **Status**: Fixed by v7.8.0 (finding 12). `PayloadSanitizer` removes fields that match sensitive patterns before dispatch.

- **Risk (Inbound)**: Webhook error logs may contain sensitive payload data.
- **Mitigation**: Logs include webhook_id and delivery_id, not full payloads.
- **Gap**: The `$request->getContent()` used in signature validation contains the full webhook body. If logging level is DEBUG, framework middleware could log the raw request body. Ensure log levels in production do not include raw webhook payloads.

### Denial of Service
- **Risk (Inbound)**: Flood of webhook requests exhausting processing capacity.
- **Mitigation**: `api.rate_limit:webhook` middleware on all inbound webhook routes.
- **Gap**: Webhook processing may trigger expensive downstream operations (database writes, external API calls). Rate limiting at the HTTP layer may not prevent queue exhaustion if many valid webhooks arrive in a burst. Consider per-provider queue isolation.

- **Risk (Outbound)**: Customer webhook endpoint is slow or unresponsive, causing queue backlog.
- **Mitigation**: Configurable timeout per webhook (`$webhook->timeout_seconds`). Exponential backoff (1m, 5m, 15m). Job retries allowed for 24 hours then marked as permanently failed.
- **Gap**: No circuit breaker for persistently failing webhook endpoints. A misconfigured webhook could generate retries indefinitely for 24 hours, consuming queue capacity. Implement automatic webhook deactivation after N consecutive failures.

### Elevation of Privilege
- **Risk (Inbound)**: Crafted webhook payload triggers unintended business logic (e.g., fake payment confirmation approving a card issuance).
- **Mitigation**: Signature validation ensures payload authenticity. Controllers should verify the event type and cross-reference with internal state (e.g., confirm a pending payment exists before marking it complete).
- **Gap**: Verify that all webhook controllers perform state validation (checking that the referenced entity exists and is in the expected state) rather than blindly trusting the webhook payload content. A valid-signature webhook with a crafted payment ID could reference a different user's payment if entity-level authorization is missing.

- **Risk (Outbound)**: Webhook subscriber escalates privileges by manipulating the webhook registration to receive events from other tenants.
- **Mitigation**: Webhook model should be tenant-scoped, ensuring subscribers only receive events for their tenant.
- **Gap**: Verify that `Webhook::active()->forEvent()` query is tenant-scoped. If the Webhook model does not use `UsesTenantConnection` or a global scope, a webhook registered by Tenant A could receive events from Tenant B.

---

## 6. Public MCP Server (v7.11.0+)

**Flow**: AI agent discovers `https://mcp.zelta.app/mcp` -> Dynamic Client Registration at `/oauth/register` -> OAuth authorization (Laravel Passport) -> bearer token -> JSON-RPC `tools/call` -> `McpOAuthGuard` resolves token + `Auth::shouldUse('api')` -> scope check -> tool execution (some tools move money: `payments:write`, `ramp:write`, `sms:send`).

**Entry points**: `mcp.zelta.app` subdomain routes (`app/Domain/MCP/Routes/api.php`, minimal middleware — no CSRF, no Sanctum, no web session), `/oauth/register` DCR endpoint.

### Spoofing
- **Risk**: Rogue MCP client impersonates a legitimate one; anonymous DCR is by design, so client identity is weak.
- **Mitigation**: User consent happens at OAuth authorization time; tokens are user-bound; redirect-URI validation is strict (literal `127.0.0.1` per RFC 8252 §7.3, `http://localhost` rejected).
- **Gap**: Client metadata (name) is self-asserted at DCR — a client named "Claude" can be anyone. Consent screens must not imply verified client identity.

### Tampering
- **Risk**: Tool-call parameter manipulation by a prompt-injected agent (the *authorized* client sends attacker-chosen amounts/recipients).
- **Mitigation**: Daily spending limit on payment-class tools. Since v7.18.1 the user picks it on the consent screen from the offered values (USD 50, 500, 2,000, 10,000 or no limit), and a missing or unknown value gets `MCP_DEFAULT_DAILY_LIMIT_MINOR` (default $500). Before v7.18.1 the chosen limit was not saved, so spending tools failed closed with `NO_POLICY`. Amounts are converted major→minor via bcmath; `is_write` tools are annotated for client-side confirmation hints.
- **Gap**: `exchange.trade` is deliberately not counted against the spending limit (documented in `config/mcp.php`) — a prompt-injected agent can churn trades without tripping a cap. Re-evaluate when exchange goes beyond idempotent quotes.

### Repudiation
- **Risk**: Disputed agent-initiated payments ("I never told my agent to do that").
- **Mitigation**: Passport token + user binding on every call; payment tools route through the same domain sagas as first-party clients (event-sourced audit trail).
- **Gap**: The JSON-RPC layer should retain request-level logs (tool name, params hash, client id) long enough for dispute windows; verify retention.

### Information Disclosure
- **Risk**: Read-scope tools (`accounts:read`, `transactions:read`) exfiltrate financial history to a hostile agent runtime once the user consents.
- **Mitigation**: Scope-gated catalog; per-tool kill-switches (`MCP_TOOL_*`); `WWW-Authenticate: Bearer resource_metadata=...` on 401 keeps discovery within spec.
- **Gap**: Consent is all-or-nothing per scope; no per-tool consent granularity. Document this trust boundary for users — once an agent holds `accounts:read`, every read tool in that scope is reachable.

### Denial of Service
- **Risk**: Anonymous DCR + `tools/list` are reachable pre-auth; a flood exhausts Passport/registration or hot tools exhaust downstream domains.
- **Mitigation**: `config('mcp.php')` `rate_limits` block; per-tool kill-switches disable a hot tool without a deploy; the per-user spending limit caps payment-tool value.
- **Gap**: Verify DCR and the token endpoint are rate-limited independently of authenticated tool calls. The spending limit bounds value, not raw call volume on read tools.

### Elevation of Privilege
- **Risk**: Scope escalation — a token granted `transactions:read` invokes `payments:write`; or the spending limit is evaded per-client.
- **Mitigation**: Scopes are snake_case with a `:` separator; `Scope::can()` is case-sensitive and checked per tool. Since v7.18.1 the spending limit is keyed on the user's approval of one client (`grant:{client}:{user}`), so refreshed or re-issued tokens share one allowance. A token without a user keeps a token-scoped key and fails closed.
- **Gap**: Verify scope strings match exactly (no prefix/substring match). The daily spending limit binds per user and client, not per user, so one user who approves many DCR clients gets one allowance for each of them. The consent screen also offers no limit at all. `exchange.trade` being uncounted (above) is the known carve-out.

---

## 7. Non-Custodial Wallet Send (Privy Bridge + Prepare/Submit) (v7.12.0+)

**Flow**: Privy issues a session JWT -> `POST /api/v1/auth/privy-login` -> `PrivyJwtVerifier` validates the ES256 signature against cached JWKS + `iss`/`aud`/expiry -> `PrivyAccountLinker` (by `privy_user_id`, else link the account with the same email, else create) -> Sanctum token. Send: `POST /api/v1/wallet/transactions/prepare` builds the unsigned Solana message / ERC-4337 UserOp hash (Pimlico-sponsored) and writes a `pending` `wallet_send_record` -> device signs -> `POST /api/v1/wallet/transactions/submit` -> backend co-signs (Solana fee payer at account index 0) and broadcasts.

**Entry points**: `/api/v1/auth/privy-login`, `/api/v1/wallet/addresses`, `/api/v1/wallet/transactions/{prepare,submit}`.

### Spoofing
- **Risk**: Forged Privy JWT, alg-confusion, or a token minted for a different Privy app exchanged for a Sanctum session.
- **Mitigation**: `PrivyJwtVerifier` verifies the ES256 signature against Privy's JWKS (cached `privy:jwks`) and enforces `iss === config('privy.issuer')`, `aud === config('privy.app_id')`, expiry. `GuzzleHttp\ClientInterface` must be bound or the verifier 500s.
- **Gap**: JWKS is cached — verify a stale-key window cannot accept a key Privy has rotated out, and that `alg` is pinned to ES256 (no `none`/HS256-against-public-key confusion).

### Tampering
- **Risk**: Changing recipient/amount between prepare and submit, or submitting another user's `pending` record.
- **Mitigation**: The device signs the exact opaque bytes the backend built; Solana two-signer message is `[sponsor, sender]`, sponsor co-signs the SAME bytes. `submit` looks the record up by the authenticated `user_id` and the intent id, so another user's intent returns 404 `INTENT_NOT_FOUND`. Since v7.18.0 `submit` holds a per-intent cache lock, and a second submit while the first is running gets 409 `SUBMIT_IN_PROGRESS`. A send whose outcome is unclear after a timeout or a server error stays `submitted` until the chain settles it, instead of being marked failed.
- **Gap**: Verify that the device signature is verified against the sender key before broadcast, and that the submit lock (120 seconds) cannot expire while a broadcast is still running and let a second broadcast through.

### Repudiation
- **Risk**: User disputes a send they signed.
- **Mitigation**: `wallet_send_record` tracks status + `tx_hash`; confirmation reconciled by `PollEvmWalletSendConfirmations` / `HeliusTransactionProcessor`. The on-chain signature is non-repudiable.
- **Gap**: None material — the device-held key signs. Account-recovery (Privy passkey) is the dispute boundary.

### Information Disclosure
- **Risk**: Backend exposure of key material.
- **Mitigation**: Backend never holds the user's private key (Privy + device). Only the platform Solana **sponsor** secret (`WALLET_SOLANA_SPONSOR_SECRET_KEY`) is server-side, used solely as fee payer.
- **Gap**: Verify the sponsor secret loads only from the secret manager (never logged) and that `wallet:inspect-user`/logs never print signatures or the sponsor key.

### Denial of Service
- **Risk (financial DoS)**: Sponsored sends cost real gas/SOL — a scripted account or spike drains the Pimlico paymaster / sponsor account.
- **Mitigation**: `SponsorshipBudget` caps sends per user (30/day) and across the platform (5000/day) with UTC-day cache counters (`Cache::add`+`increment`), returning 429. Prepare reserves the user's unit and checks the global count; the global unit is taken at submit, so abandoned intents do not use it up. An optional daily USD budget (`WALLET_SPONSORSHIP_DAILY_BUDGET_USD`) adds a value ceiling. `solana:check-sponsor-balance` alerts hourly, and Ethereum L1 sends are disabled by default.
- **Gap**: Counters live in cache — a `cache:clear`/Redis flush resets the day's counts and reopens the window. The USD budget is optional and trails in-flight sends, so a burst can overshoot it.

### Elevation of Privilege
- **Risk**: Registering another user's address, or steering the Privy account lookup into a victim account. Pre-account hijacking: someone registers a victim's address with a password before the victim signs in with Privy, and keeps a way in after the link.
- **Mitigation**: `POST /api/v1/wallet/addresses` writes against the authenticated user's `uuid` (EVM lowercased, Solana case-sensitive). `PrivyAccountLinker` links an existing account only by the Privy-verified email and only when it has no `privy_user_id` and no confirmed two-factor authentication (otherwise 409 `EMAIL_ALREADY_EXISTS`; a two-factor refusal writes `auth.privy_link_refused_two_factor`), under `lockForUpdate`, with the unique `privy_user_id` index as backstop. If the account's email was never verified, the link replaces the password, clears 2FA and the social link, and ends API tokens, OAuth grants, sessions, remember-me, mobile devices (passkey/biometric keys, push tokens) and API keys. Every link writes an `auth.privy_identity_linked` audit row.
- **Gap**: An account already linked to Privy that later turns on two-factor authentication can still sign in with the email code alone, on mobile and on the web (the Privy flows have no TOTP step). Verify that address registration cannot overwrite another user's active row.

---

## 8. IAP Receipt Verification (Apple / Google) (v7.13.0+)

**Flow**: Mobile submits a store receipt -> `POST /api/v1/subscription/iap/verify` -> currency/plan gates -> `AppleReceiptVerifier` (JWS x5c chain pinned to Apple Root CA G3) / `GooglePlayReceiptVerifier` (Play Developer API) -> Family Sharing + account-binding + multi-store conflict gates -> persist `iap_subscriptions` + `iap_receipts` + revenue outbox. Store webhooks (Apple V2 JWS, Google RTDN OIDC) dedupe via `processed_webhook_events`.

**Entry points**: `/api/v1/subscription/iap/verify` (Sanctum, `throttle:10,1`), `/api/webhooks/apple/notifications`, `/api/webhooks/google/play`.

### Spoofing
- **Risk**: Self-crafted receipt forges a Pro entitlement; fake store webhook.
- **Mitigation**: Apple JWS x5c chain validated to the pinned Apple Root CA G3 fingerprint; Google tokens verified against the Play Developer API; Google RTDN requires an `accounts.google.com` OIDC bearer (`aud` checked); Apple webhooks re-validate the chain.
- **Gap**: `APPLE_JWS_VERIFICATION_BYPASS=true` is a full auth-bypass for the entire Apple IAP surface — ignored + logged ERROR in production and FAILed by `ops:verify-env`, but verify the `app()->environment('production')` gate cannot be sidestepped via env/config-cache. Highest-severity finding in this flow.

### Tampering
- **Risk**: Altering receipt fields (product id, amount, expiry) for a higher tier / longer period.
- **Mitigation**: Verified facts come from the JWS payload / Play API response, not the request body; plan resolved from the verified `productId`; amounts in minor units.
- **Gap**: Verify the persisted period/expiry derives strictly from the verified transaction, never a client-supplied envelope field.

### Repudiation
- **Risk**: Disputes over what was purchased / refunded.
- **Mitigation**: `iap_subscription_events` append-only log; `iap_receipts` stores the verified receipt; revenue outbox idempotent on `(source_type, source_event_id, event_type)`; refunds emit negative-amount rows (ADR-0004).
- **Gap**: None material.

### Information Disclosure
- **Risk**: Leakage of raw receipts / original transaction ids in logs or after GDPR erasure.
- **Mitigation**: `IapReceiptPseudonymiser` HMAC-pseudonymises (`IAP_RECEIPT_PEPPER`); GDPR erasure nulls raw ids, keeping only the HMAC hash for post-erasure webhook matching.
- **Gap**: The pepper is one-way and **must never be rotated** — rotation (or an empty pepper) permanently breaks post-erasure webhook lookups. `pseudonymise()` hard-throws on an empty pepper in prod/staging; verify it lives in the secret manager and is never logged.

### Denial of Service
- **Risk**: Receipt-verification flood (each call fans out to Apple/Google + writes revenue rows).
- **Mitigation**: `throttle:10,1` per user on `/iap/verify`; store webhooks return 200 even on error (controllers log + acknowledge) so transient failures don't trigger infinite store retries against expensive logic.
- **Gap**: Verify the outbox sweep (`ProjectRevenueOutbox`, every 5 min, `attempts < max`) cannot wedge on a poison row.

### Elevation of Privilege
- **Risk**: Replaying a valid receipt against a different Zelta account to grant it Pro.
- **Mitigation**: Account binding — Apple `appAccountToken` must equal `users.uuid`; Google `obfuscatedExternalAccountId` must equal `sha256(users.uuid)`; an id owned by another user yields ERR_SUB_002 `different_zelta_user`.
- **Gap**: When the account token is **absent**, the binding is accepted (Sanctum bearer is the fallback). Verify a token-less receipt cannot be replayed across accounts before the per-original-transaction-id ownership check catches it.

---

## 9. Bridge.xyz Ramp (Webhook + VA Provisioning + Dev Fee) (v7.15.0+)

**Flow**: User completes Bridge KYC -> `customer.kyc_link_completed` webhook -> auto-provision a virtual account if a Polygon address exists, else `BlockchainAddressBridgeObserver` retries on address registration. Fiat deposit -> `virtual_account.activity` / `transfer.*` webhook -> credited. `SubscriptionTierChanged` -> PATCH `developer_fee_bps` (Free=75 / Pro=0, the 0.75% Zelta markup). Single webhook endpoint, asymmetric-signature verified.

**Entry points**: `POST /api/v1/webhooks/bridge`, `GET /api/v1/user/bridge-setup-status`, `POST /api/v1/user/bridge-kyc-link`.

### Spoofing
- **Risk**: Forged webhook (fake KYC approval / fake deposit) impersonating Bridge.
- **Mitigation**: `BridgeWebhookVerifier` verifies `X-Webhook-Signature: t=<unix_ms>,v0=<base64>`, RSA-SHA256 over `<t>.<body>` against `BRIDGE_WEBHOOK_PUBLIC_KEY`; legacy HMAC `v1` auto-detected as fallback. The empty-credentials dev passthrough fires only when both creds are empty AND non-production; production with no credential 401s every webhook.
- **Gap**: The asymmetric scheme (timestamp units, RSA padding) is **unverified against real live bytes** — confirm against a real sandbox event before go-live. `ops:verify-env` FAILs when Bridge is active with no webhook credential.

### Tampering
- **Risk**: Altering a `virtual_account.activity` amount, or replaying a captured webhook.
- **Mitigation**: Signature covers `<t>.<body>`; event-level dedupe via `processed_webhook_events (provider='bridge', event_id)`; credited amount derives from the verified payload tied to the user's `virtual_account_id`.
- **Gap**: Replay-window/timestamp tolerance is not yet confirmed against live payloads (units unverified). Verify a captured valid webhook cannot be replayed outside a tight window and that Bridge `event_id` reuse is handled (logged "duplicate event ignored").

### Repudiation
- **Risk**: Disputes over deposits / VA state.
- **Mitigation**: `ramp_sessions` (incl. retroactive `bridge_initiated` rows), `bridge_customers` state, structured per-handler logs; `bridge:inspect-user` dumps the full read-only state.
- **Gap**: None material.

### Information Disclosure
- **Risk**: Leakage of bank deposit instructions or KYC PII.
- **Mitigation**: `ramp_sessions.deposit_instructions` is encrypted at rest; Bridge KYC state is partitioned in `bridge_customers.kyc_status`, separate from Ondato `users.kyc_status`.
- **Gap**: Verify the encrypted cast covers all deposit-instruction fields and that webhook metadata is whitelisted (`array_intersect_key`, no raw payload persistence).

### Denial of Service
- **Risk**: Webhook flood, or a VA-provisioning storm against the Bridge API.
- **Mitigation**: `api.rate_limit:webhook` on the endpoint; provisioning is event-driven (KYC completion / address registration), not user-pollable.
- **Gap**: Verify `BlockchainAddressBridgeObserver` retries cannot loop on address churn and exhaust Bridge API quota.

### Elevation of Privilege
- **Risk**: Zeroing the 0.75% markup (`developer_fee_bps`) without paying for Pro.
- **Mitigation**: `developer_fee_bps` is PATCHed only by the `SubscriptionTierChanged` listener (queued) and the operator command `bridge:sync-dev-fee`.
- **Gap**: Verify nothing outside the legitimate subscription path can emit `SubscriptionTierChanged` or drive a Free user's fee to 0, and that a queued-listener failure (no worker) leaves the fee at the safe Free default, not unset.

---

## 10. Virtual Cards with Lepo Finance (Webhooks, Top-Ups, 3-D Secure Codes) (v7.18.0+)

**Flow**: A user in the closed pilot opens a card through `POST /api/v1/cards/issued` -> the provider-neutral card layer (`app/Domain/CardIssuance/Providers/`) calls Lepo Finance -> card details are shown only on the card partner's secure page through a short-lived signed link. "Add to card": `POST /api/v1/cards/issued/{card}/topups` -> the wallet sends USDC -> a pipeline finds the deposit, converts it to US dollars and loads the card. Lepo sends card, transaction and 3-D Secure events to `POST /api/v1/webhooks/lepo`.

**Entry points**: `/api/v1/cards/issued/*` (Sanctum), `/api/v1/webhooks/lepo` (public, signed). Cards stay off until `CARD_PROVIDERS_ENABLED=lepo` is set, and only pilot users get them (`CARD_PROVIDER_LEPO_PILOT_ONLY=true`, `CARD_PROVIDER_LEPO_PILOT_USERS`). Top-ups stay off through `CARD_TOPUPS_ENABLED=false`. When switched on, top-ups and withdrawals are offered only to pilot users while the pilot is on (v7.19.1).

### Spoofing
- **Risk**: A forged webhook that changes card state, records a fake transaction or plants a 3-D Secure code.
- **Mitigation**: `LepoWebhookVerifier` checks `X-LepoFinance-Signature`, a lowercase hex HMAC-SHA256 of the raw body, with `hash_equals()`. Without a secret, unsigned webhooks are accepted only in local and testing. `ops:verify-env` checks the Lepo settings before a deploy.
- **Gap**: The signature covers only the body and has no timestamp. A captured webhook stays valid, so protection against replay rests on deduplication by event id.

### Tampering
- **Risk**: A top-up that converts or loads twice, or credits the wrong card.
- **Mitigation**: Lepo's conversion and load calls cannot be repeated safely, so the pipeline never repeats them. An unclear result stops for an operator, who resolves it with `cards:resolve-topup`. Top-up and card actions require an `Idempotency-Key` (`idempotency.required`). Webhooks are deduplicated on `processed_webhook_events (provider='lepo', event_id)` and processed once in a queued job.
- **Gap**: Verify that concurrent workers cannot pick up the same top-up step, and that a deposit can only be matched to the top-up it belongs to.

### Repudiation
- **Risk**: A user disputes a top-up or a card payment.
- **Mitigation**: Each top-up records the wallet transaction it came from. Card transactions reach the app in one shape (type, direction, positive amount, one status). `cards:inspect-user` shows support the card and top-up state.
- **Gap**: Verify that an operator's `cards:resolve-topup` decision is recorded with the operator's identity.

### Information Disclosure
- **Risk**: Card numbers or 3-D Secure codes leaking into logs, the database, push messages or another user's session.
- **Mitigation**: Card numbers are never handled by the backend; the app opens the card partner's secure page through a signed link that expires after five minutes. A 3-D Secure code is kept encrypted in the cache for at most ten minutes and is never written to the database or the logs. The webhook payload is redacted before it is queued. The push and the `cards.3ds.code` event only say that a code is waiting. The code is returned only by `GET /api/v1/cards/issued/{card}/3ds/code`, which looks the card up by the authenticated user, with `Cache-Control: no-store, private`.
- **Gap**: Verify that `LepoRedactor` covers every field that can carry a code or card data, including error responses from Lepo.

### Denial of Service
- **Risk**: A webhook flood, or top-up requests that tie up the pipeline.
- **Mitigation**: `api.rate_limit:webhook` on the webhook route and `api.rate_limit:mutation` on card and top-up actions. A waiting top-up can be cancelled.
- **Gap**: Verify that a stuck top-up waiting for an operator does not block the user's later top-ups or other users' top-ups.

### Elevation of Privilege
- **Risk**: A user outside the pilot opens a card, or a user acts on another user's card.
- **Mitigation**: The provider is offered only when it is listed in `CARD_PROVIDERS_ENABLED`, and in pilot mode only to the listed users. Every card route looks the card up by the authenticated `user_id`. Card freezes placed by staff or the card issuer cannot be lifted by the cardholder (v7.17.1).
- **Gap**: Verify the pilot check runs on every card route and not only on card creation.

---

## 11. Card Withdrawals to the Wallet (v7.18.5+)

**Flow**: A pilot user asks to send money from the Lepo card back to the wallet with `POST /api/v1/cards/issued/{card}/withdrawals`. The pipeline unloads the card, exchanges the US dollars to USDC and creates a withdrawal request at Lepo. Lepo emails the user an 8-character code. The user enters it in the app, and `POST /api/v1/cards/issued/{card}/withdrawals/{withdrawal}/confirm` passes it on. Delivery is seen by our EVM mirror or reported by Lepo. `AdvanceLepoWithdrawals` moves each withdrawal one step at a time.

**Entry points**: `/api/v1/cards/issued/{card}/withdrawals*` (Sanctum, `idempotency.required` and `api.rate_limit:mutation` on the POST routes) and `POST /api/v1/webhooks/lepo` for the `card.unload` and `wallet.withdrawal` events. The feature is off until `CARD_WITHDRAWALS_ENABLED=true` and `LEPO_WITHDRAWAL_CHAIN_CODES` names at least one network. While the pilot is on, only pilot users see it.

**Balance note (v7.19.0)**: Custodial balances change only through `LedgerPostingService`. Card withdrawals do not touch custodial balances, because the money leaves the card at Lepo and arrives in the user's own non-custodial wallet.

### Spoofing
- **Risk**: An attacker with a stolen session sends the card money to an address the attacker controls.
- **Mitigation**: The server picks the destination. It is the user's newest active Privy smart-account address on the network in `blockchain_addresses`, and it is copied onto the withdrawal row at the start. A request body with `destination_address`, `address` or `to` is refused with `ERR_CARDS_036`. An address registered less than 24 hours ago is refused with `ERR_CARDS_045`. The emailed code is a second factor that a stolen session alone does not have.
- **Gap**: Verify that no later step reads the address from anywhere but the row.

### Tampering
- **Risk**: A retried or concurrent step unloads the card twice or sends the money twice.
- **Mitigation**: The unload, the exchange, the withdrawal request and the confirm each save a UUID idempotency key before the call. A call with an unclear answer is never repeated. Reads decide its outcome within 15 minutes, and otherwise the withdrawal stops in `needs_attention`. An operator closes or continues it with `cards:resolve-withdrawal`. A user has one money flow at a time under the lock `cards:lepo:money:{user_id}`, so a top-up and a withdrawal never run together.
- **Gap**: Verify that a `resume` by an operator repeats a timed-out request only once and with the same key.

### Repudiation
- **Risk**: A user says a withdrawal never arrived, or an operator decision cannot be traced.
- **Mitigation**: Every state change is written to the append-only `card_withdrawal_events` table. `cards:resolve-withdrawal` requires `--note` and `--operator-email`. `cards:inspect-withdrawal` shows the row, its audit trail and the live reads at Lepo.
- **Gap**: Verify that the delivery evidence (transaction hash or Lepo record) is stored on the row before it shows completed.

### Information Disclosure
- **Risk**: The emailed code leaks and is replayed by someone else.
- **Mitigation**: The code passes through the confirm call only. It is never stored, logged, queued or put into an event. Telescope ignores the confirm path. Confirm attempts are limited to 5 in 10 minutes, and a new code can be asked for at most 5 times, once a minute.
- **Gap**: Verify that error responses from Lepo on confirm are redacted before they are logged.

### Denial of Service
- **Risk**: A stuck withdrawal blocks the user's other money flows.
- **Mitigation**: A withdrawal that has not reached the unload is cancelled (`withdrawals_disabled`) while the switch is off. Rows past the unload keep moving, so the money is not left between steps.
- **Gap**: Verify that a withdrawal in `needs_attention` is visible to support and does not hold the money lock forever.

### Elevation of Privilege
- **Risk**: A user withdraws from another user's card or outside the pilot.
- **Mitigation**: Every route looks the card up by the authenticated user. The feature is offered only when the switch is on, a network is usable and the user passes the pilot check.
- **Gap**: Verify the pilot check runs on start, confirm and resend, and not only when the app asks whether to show the button.

---

## Summary of Critical Findings

Findings 1 to 15 were fixed by v7.8.0, as the Status lines in flows 1 to 5 describe. Findings 16 to 30 are open items to verify.

| # | Finding | Severity | Flow |
|---|---------|----------|------|
| 1 | JIT funding balance check + hold lacks `lockForUpdate()` — TOCTOU race condition | **Critical** | Payment Auth |
| 2 | Outbound webhook SSRF — no URL validation against private IP ranges | **Critical** | Webhook |
| 3 | Bridge quote not stored server-side — client can submit tampered quote object | **High** | Cross-Chain |
| 4 | ZK private inputs in temp files not guaranteed to be securely deleted | **High** | ZK Proofs |
| 5 | Open Banking webhook uses session-based state (fragile, session fixation risk) | **High** | Webhook |
| 6 | No concurrency limit on ZK proof generation (CPU exhaustion via subprocess spawning) | **High** | ZK Proofs |
| 7 | `$allowWithoutTenant` is publicly writable static, could be globally toggled | **Medium** | Tenant Isolation |
| 8 | Coinbase/Paysera webhooks lack timestamp — replay attacks possible | **Medium** | Webhook |
| 9 | No per-card-token rate limiting on JIT authorization requests | **Medium** | Payment Auth |
| 10 | Bridge sender address not verified against user's registered wallets | **Medium** | Cross-Chain |
| 11 | No HTTPS enforcement on outbound webhook URLs | **Medium** | Webhook |
| 12 | Outbound webhook payloads not sanitized for sensitive fields | **Medium** | Webhook |
| 13 | Circuit file integrity not cryptographically verified before proof generation | **Medium** | ZK Proofs |
| 14 | No bridge-specific value/frequency limits (card spend limits don't apply) | **Low** | Cross-Chain |
| 15 | Marqeta HMAC signature is optional when secret not configured | **Low** | Payment Auth |
| 16 | `APPLE_JWS_VERIFICATION_BYPASS` is a full IAP auth-bypass — verify the production gate cannot be sidestepped | **Critical** | IAP Verify |
| 17 | Bridge asymmetric webhook signature (timestamp units / RSA padding) unverified against live bytes | **High** | Bridge Ramp |
| 18 | Sponsorship caps are cache-counter based — a cache flush resets the day's per-user/global limits | **High** | Wallet Send |
| 19 | MCP `exchange.trade` is not counted against the daily spending limit (deliberate carve-out) | **Medium** | MCP Server |
| 20 | MCP daily spending limit binds per user and client (since v7.18.1), so a user who approves many DCR clients gets one allowance each | **Medium** | MCP Server |
| 21 | IAP account binding is accepted when the store account token is absent — replay-across-accounts risk | **Medium** | IAP Verify |
| 22 | Privy JWKS is cached — verify a rotated-out key cannot be accepted within the stale window | **Medium** | Wallet Send |
| 23 | Bridge `developer_fee_bps` markup zeroed by any path that can emit `SubscriptionTierChanged` | **Medium** | Bridge Ramp |
| 24 | Card top-up conversion or load sent twice under concurrent workers or retries | **High** | Virtual Cards |
| 25 | 3-D Secure code or card data reaching logs, queued payloads or another user | **High** | Virtual Cards |
| 26 | Lepo webhook signature has no timestamp — replay protection rests on event-id deduplication | **Medium** | Virtual Cards |
| 27 | Pilot gating checked only at card creation | **Medium** | Virtual Cards |
| 28 | Card withdrawal destination substituted by a stolen session or a request field | **High** | Card Withdrawals |
| 29 | Emailed withdrawal code intercepted or replayed | **High** | Card Withdrawals |
| 30 | Card unloaded twice under retries or concurrent workers | **High** | Card Withdrawals |

---

*Document Version: 7.19.2*
*Updated: June 11, 2026 (v7.15.0 — flows 6–9 added: public MCP server, non-custodial wallet send, IAP verify, Bridge.xyz ramp)*
*Updated: November 23, 2026 (v7.18.0 — fixed findings marked, flows 4 and 7 updated, flow 10 added for virtual cards)*
*Updated: November 24, 2026 (v7.18.1 — flow 6 updated for the saved MCP consent spending limit)*
*Updated: November 30, 2026 (v7.19.2 — flow 11 added for card withdrawals)*
