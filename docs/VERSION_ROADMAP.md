# FinAegis Version Roadmap

## Strategic Vision

FinAegis is an **open-source reference platform** for core banking software, with a strong developer experience, comprehensive test coverage and deployment tooling.

> FinAegis is open-source software. Using it does not make a deployment compliant. Licensing and regulatory compliance are the responsibility of the operator of each deployment. Nothing here is legal advice.

*Named third-party providers in this roadmap: Integration adapters for third-party APIs; no partnership or endorsement implied. The Global Currency Unit (GCU) referenced here is a software demonstration: it is not issued, offered or sold to anyone and has no monetary value.*

---

## Version 1.1.0 - Foundation Hardening (COMPLETED)

**Release Date**: January 11, 2026
**Theme**: Code Quality & Test Coverage

### Achievements

| Metric | Before | After | Improvement |
|--------|--------|-------|-------------|
| PHPStan Level | 5 | **8** | +3 levels |
| PHPStan Baseline | 54,632 lines | 9,007 lines | **83% reduction** |
| Test Files | 458 | 499 | +41 files |
| Behat Features | 1 | 22 | +21 features |
| Domain Test Suites | Partial | Complete | 6 new suites |

### Delivered Features
- Comprehensive domain unit tests (Banking, Governance, User, Compliance, Treasury, Lending)
- PHPStan Level 8 compliance with null-safe operators
- CI/CD security audit enforcement
- Event sourcing aggregate return type fixes

---

## Version 1.2.0 - Feature Completion (COMPLETED)

**Release Date**: January 13, 2026
**Theme**: Complete the Platform, Bridge the Gaps

### Achievements

| Category | Deliverables |
|----------|--------------|
| Integration Bridges | Agent-Payment, Agent-KYC, Agent-MCP bridges |
| Enhanced Features | Yield Optimization, EDD Workflows, Batch Processing |
| Observability | 10 Grafana dashboards, Prometheus alerting rules |
| Domain Completions | StablecoinReserve model, Paysera integration |
| TODO Cleanup | 10 TODOs resolved, 2 deferred (external blockers) |

### Focus Areas

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    v1.2.0 FEATURE COMPLETION                            │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  ┌─────────────────┐    ┌─────────────────┐    ┌─────────────────┐    │
│  │   INTEGRATION   │    │    ENHANCED     │    │   OPERATIONAL   │    │
│  │     BRIDGES     │    │    FEATURES     │    │    READINESS    │    │
│  │                 │    │                 │    │                 │    │
│  │ • Agent-Payment │    │ • Yield Optim.  │    │ • Metrics       │    │
│  │ • Agent-KYC     │    │ • EDD Workflows │    │ • Dashboards    │    │
│  │ • Agent-AI      │    │ • Batch Process │    │ • Alerting      │    │
│  └─────────────────┘    └─────────────────┘    └─────────────────┘    │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### Priority 1: Integration Bridges (Phase 6 Completion)

#### 1.1 Agent Payment Bridge
```php
// Connect Agent Protocol to Payment System
class AgentPaymentBridgeService
{
    public function linkWalletToAccount(string $agentDid, string $accountId): void;
    public function processAgentPayment(AgentTransaction $tx): PaymentResult;
    public function syncBalances(string $agentDid): void;
}
```
**Impact**: Enables AI agents to execute real financial transactions
**Effort**: Medium | **Value**: Critical

#### 1.2 Agent Compliance Bridge
```php
// Unified KYC across human and AI agents
class AgentComplianceBridgeService
{
    public function inheritKycFromUser(string $agentDid, string $userId): void;
    public function mapAgentKycTier(AgentKycLevel $level): ComplianceTier;
    public function verifyAgentCompliance(string $agentDid): ComplianceResult;
}
```
**Impact**: Compliance tooling for AI-driven transactions
**Effort**: Medium | **Value**: Critical

#### 1.3 Agent MCP Bridge
```php
// AI Framework integration with Agent Protocol
class AgentMCPBridgeService
{
    public function executeToolAsAgent(string $agentDid, MCPTool $tool): ToolResult;
    public function registerAgentTools(Agent $agent): void;
    public function auditAgentToolUsage(string $agentDid): AuditLog;
}
```
**Impact**: AI agents can use banking tools with proper authorization
**Effort**: Medium | **Value**: High

### Priority 2: Enhanced Features

#### 2.1 Treasury Yield Optimization
```php
// Complete the portfolio optimization system
class YieldOptimizationService
{
    public function optimizePortfolio(Portfolio $portfolio): OptimizationResult;
    public function calculateExpectedYield(Portfolio $portfolio): YieldProjection;
    public function suggestRebalancing(Portfolio $portfolio): RebalancingPlan;
    public function backtest(Strategy $strategy, DateRange $period): BacktestResult;
}
```
**Impact**: Automated treasury management
**Effort**: High | **Value**: High

#### 2.2 Enhanced Due Diligence (EDD)
```php
// Advanced compliance workflows
class EnhancedDueDiligenceService
{
    public function initiateEDD(string $customerId): EDDWorkflow;
    public function collectDocuments(EDDWorkflow $workflow, array $documents): void;
    public function performRiskAssessment(EDDWorkflow $workflow): RiskScore;
    public function schedulePeriodicReview(string $customerId, Interval $interval): void;
}
```
**Impact**: Compliance tooling (EDD workflows) for high-risk customers
**Effort**: Medium | **Value**: High

#### 2.3 Batch Processing Completion
```php
// Complete scheduled and cancellation logic
class BatchProcessingService
{
    public function scheduleBatch(Batch $batch, Carbon $executeAt): string;
    public function cancelScheduledBatch(string $batchId): bool;
    public function processBatchWithProgress(Batch $batch): BatchResult;
    public function retryFailedItems(string $batchId): BatchResult;
}
```
**Impact**: Efficient bulk operations
**Effort**: Low | **Value**: Medium

### Priority 3: Operational Readiness

#### 3.1 Observability Stack
```yaml
Metrics:
  - API response times (p50, p95, p99)
  - Transaction processing latency
  - Queue depths and processing times
  - Event sourcing replay times
  - NAV calculation accuracy

Dashboards:
  - Platform Health Overview
  - Domain-specific dashboards (Exchange, Lending, Treasury)
  - Agent Protocol activity
  - Compliance monitoring
  - Financial reconciliation
```

#### 3.2 Alerting Rules
```yaml
Critical Alerts:
  - Transaction settlement failures
  - Compliance check timeouts
  - NAV calculation deviations > 0.1%
  - Database replication lag > 5s
  - Queue backlog > 10,000 items

Warning Alerts:
  - API error rate > 1%
  - Response time p99 > 2s
  - Cache hit rate < 80%
  - Disk usage > 80%
```

### Success Metrics v1.2.0

| Metric | Current | Target |
|--------|---------|--------|
| TODO/FIXME Items | 14 | 0 |
| Phase 6 Integration | Incomplete | Complete |
| Grafana Dashboards | 0 | 10+ |
| Alert Rules | Basic | Comprehensive |
| Agent Protocol Coverage | 60% | 95% |

---

## Version 1.4.1 - Cache Configuration Fix (COMPLETED)

**Release Date**: January 27, 2026
**Theme**: Production Stability Patch

### Summary

Fixes a critical issue where `php artisan optimize` fails in production with "Access denied for user 'root'@'localhost'" error during the `laravel-data` caching step.

### Root Cause

When `DB_CACHE_CONNECTION` was not set in the environment file, Laravel's database cache driver would not properly inherit the configured database credentials, instead falling back to hardcoded MySQL defaults (`root` with empty password).

### Fix Applied

| File | Change |
|------|--------|
| `config/cache.php` | `DB_CACHE_CONNECTION` now defaults to `DB_CONNECTION` value |
| `config/cache.php` | `lock_connection` also inherits from `DB_CONNECTION` |
| `.env.example` | Added documentation for `DB_CACHE_CONNECTION` option |

### Upgrade Notes

No action required. The fix automatically uses your configured `DB_CONNECTION` for cache operations when `DB_CACHE_CONNECTION` is not explicitly set.

---

## Version 1.4.0 - Test Coverage Expansion (COMPLETED)

**Release Date**: January 27, 2026
**Theme**: Comprehensive Domain Test Coverage

### Achievements

| Category | Deliverables |
|----------|--------------|
| AI Domain | 55 unit tests (ConsensusBuilder, AIAgentService, ToolRegistry) |
| Batch Domain | 37 unit tests (ProcessBatchItemActivity, BatchJobData) |
| CGO Domain | 70 unit tests (CgoKycService, InvestmentAgreementService, etc.) |
| FinancialInstitution Domain | 65 unit tests (ComplianceCheckService, PaymentVerificationService, etc.) |
| Fraud Domain | 18 unit tests for FraudDetectionService |
| Wallet Domain | 37 unit tests (KeyManagementService + Value Objects) |
| Regulatory Domain | 13 unit tests for ReportGeneratorService |
| Stablecoin Domain | 24 unit tests for Value Objects |
| Test Utilities | InvokesPrivateMethods helper trait |
| **Total** | **319 new domain tests** |

### Security Hardening

| Fix | Impact |
|-----|--------|
| Rate limiting threshold | Reduced auth attempts from 5 to 3 (brute force protection) |
| Session limit | Reduced max concurrent sessions from 5 to 3 |
| Token expiration | All auth controllers now use `createTokenWithScopes()` |
| API scope bypass | Removed backward compatibility bypass in `CheckApiScope` |
| Agent scope bypass | `AgentScope::hasScope()` returns false for empty scopes |

### CI/CD Improvements

- Deploy workflow improvements with proper skip handling
- Redis service for pre-deployment tests
- Fixed tar file changed warning
- APP_KEY environment variable for build artifacts

---

## Version 1.3.0 - Platform Modularity ✅ COMPLETED

**Release Date**: January 25, 2026
**GitHub Release**: https://github.com/FinAegis/core-banking-prototype-laravel/releases/tag/v1.3.0
**Theme**: Pick-and-Choose Domain Installation

### Architecture Vision

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    v1.3.0 MODULAR ARCHITECTURE                          │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  ┌───────────────────────────────────────────────────────────────────┐ │
│  │                         CORE PLATFORM                              │ │
│  │  ┌─────────┐  ┌─────────┐  ┌─────────┐  ┌─────────┐             │ │
│  │  │ Account │  │Compliance│  │  CQRS   │  │  Event  │             │ │
│  │  │ Domain  │  │  Domain  │  │   Bus   │  │Sourcing │             │ │
│  │  └─────────┘  └─────────┘  └─────────┘  └─────────┘             │ │
│  └───────────────────────────────────────────────────────────────────┘ │
│                              ▲ Required                                 │
│  ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─│─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ │
│                              ▼ Optional                                 │
│  ┌───────────────────────────────────────────────────────────────────┐ │
│  │                        OPTIONAL MODULES                            │ │
│  │  ┌─────────┐  ┌─────────┐  ┌─────────┐  ┌─────────┐             │ │
│  │  │Exchange │  │ Lending │  │Treasury │  │Stablecn │             │ │
│  │  └─────────┘  └─────────┘  └─────────┘  └─────────┘             │ │
│  │  ┌─────────┐  ┌─────────┐  ┌─────────┐  ┌─────────┐             │ │
│  │  │Governnce│  │  Agent  │  │   AI    │  │  Wallet │             │ │
│  │  │         │  │Protocol │  │Framework│  │         │             │ │
│  │  └─────────┘  └─────────┘  └─────────┘  └─────────┘             │ │
│  └───────────────────────────────────────────────────────────────────┘ │
│                                                                         │
│  ┌───────────────────────────────────────────────────────────────────┐ │
│  │                     REFERENCE IMPLEMENTATIONS                      │ │
│  │  ┌─────────────────────────────────────────────────────────────┐  │ │
│  │  │                         GCU BASKET                           │  │ │
│  │  │      (Global Currency Unit - Complete Example)               │  │ │
│  │  └─────────────────────────────────────────────────────────────┘  │ │
│  └───────────────────────────────────────────────────────────────────┘ │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### Domain Decoupling Strategy

#### 3.1 Interface Extraction
```php
// Shared contracts for cross-domain communication
namespace App\Domain\Shared\Contracts;

interface AccountOperationsInterface
{
    public function debit(AccountId $id, Money $amount, string $reference): void;
    public function credit(AccountId $id, Money $amount, string $reference): void;
    public function getBalance(AccountId $id, ?Currency $currency = null): Money;
    public function freeze(AccountId $id, string $reason): void;
}

interface ComplianceGatewayInterface
{
    public function checkKycStatus(string $entityId): KycStatus;
    public function performAmlScreening(Transaction $tx): ScreeningResult;
    public function validateTransactionLimits(Transaction $tx): ValidationResult;
}

interface ExchangeRateProviderInterface
{
    public function getRate(Currency $from, Currency $to): ExchangeRate;
    public function convert(Money $amount, Currency $targetCurrency): Money;
}
```

#### 3.2 Module Manifest System
```json
// app/Domain/Exchange/module.json
{
    "name": "finaegis/exchange",
    "version": "1.0.0",
    "description": "Trading and order matching engine",
    "dependencies": {
        "finaegis/account": "^1.0",
        "finaegis/compliance": "^1.0"
    },
    "optional": {
        "finaegis/wallet": "^1.0"
    },
    "provides": {
        "services": [
            "OrderMatchingServiceInterface",
            "LiquidityPoolServiceInterface"
        ],
        "events": [
            "OrderPlaced", "OrderMatched", "TradeExecuted"
        ]
    },
    "routes": "Routes/api.php",
    "migrations": "Database/Migrations",
    "config": "Config/exchange.php"
}
```

#### 3.3 Domain Installation Commands
```bash
# Install specific domains
php artisan domain:install exchange
php artisan domain:install lending
php artisan domain:install governance

# List available domains
php artisan domain:list

# Check domain dependencies
php artisan domain:dependencies exchange

# Remove unused domain
php artisan domain:remove lending --force
```

### GCU Reference Separation

#### 3.4 Example Directory Structure
```
examples/
└── gcu-basket/
    ├── README.md                 # Installation guide
    ├── composer.json             # Package dependencies
    ├── src/
    │   ├── GCUServiceProvider.php
    │   ├── Config/
    │   │   └── gcu.php          # Basket composition config
    │   ├── Services/
    │   │   ├── GCUBasketService.php
    │   │   ├── NAVCalculationService.php
    │   │   └── RebalancingService.php
    │   ├── Aggregates/
    │   ├── Events/
    │   └── Workflows/
    ├── database/
    ├── routes/
    └── tests/
```

### Success Metrics v1.3.0

| Metric | Current | Target |
|--------|---------|--------|
| Cross-domain Dependencies | Tight | Loose (Interface-based) |
| Module Installation Time | N/A | < 5 minutes |
| Domain Removal | Breaking | Non-breaking |
| GCU Separation | Integrated | Standalone Package |
| Developer Onboarding | 2+ hours | < 30 minutes |

---

## Version 2.0.0 - Multi-Tenancy ✅ COMPLETED

**Release Date**: January 28, 2026
**GitHub Release**: https://github.com/FinAegis/core-banking-prototype-laravel/releases/tag/v2.0.0
**Theme**: Enterprise-Ready Multi-Tenant Platform

### Delivered Features

| Phase | Deliverable | PR |
|-------|-------------|----|
| Phase 1 | Foundation POC - stancl/tenancy v3.9 setup | #328 |
| Phase 2 | Migration Infrastructure - 14 tenant migrations | #329, #337 |
| Phase 3 | Event Sourcing Integration | #330 |
| Phase 4 | Model Scoping - 83 models | #331 |
| Phase 5 | Queue Job Tenant Context | #332 |
| Phase 6 | WebSocket Channel Authorization | #333 |
| Phase 7 | Filament Admin Tenant Filtering | #334 |
| Phase 8 | Data Migration Tooling | #335 |
| Phase 9 | Security Audit | #336 |

---

## Version 2.1.0 - Security & Enterprise Features ✅ COMPLETED

**Release Date**: January 30, 2026
**GitHub Release**: https://github.com/FinAegis/core-banking-prototype-laravel/releases/tag/v2.1.0
**Theme**: Security Hardening & Enterprise Features

### Delivered Features

| Feature | Status | PR |
|---------|--------|-----|
| Hardware Wallet Integration (Ledger, Trezor) | ✅ Complete | #341 |
| Multi-Signature Wallet Support (M-of-N) | ✅ Complete | #342 |
| Real-time WebSocket Streaming | ✅ Complete | #343 |
| Kubernetes Native (Helm Charts, HPA, Istio) | ✅ Complete | #344 |
| Security Hardening (ECDSA, PBKDF2, EIP-2) | ✅ Complete | #345 |

### Strategic Pillars

```
┌─────────────────────────────────────────────────────────────────────────┐
│                       v2.0.0 MAJOR EVOLUTION                            │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │                     MULTI-TENANCY                                │   │
│  │  • Tenant isolation at database level                           │   │
│  │  • Per-tenant configuration and branding                        │   │
│  │  • Cross-tenant compliance boundaries                           │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │                     BLOCKCHAIN NATIVE                            │   │
│  │  • Multi-signature wallet support                               │   │
│  │  • Hardware wallet integration (Ledger, Trezor)                 │   │
│  │  • Cross-chain bridges (EVM, Solana, Cosmos)                    │   │
│  │  • Smart contract deployment and management                     │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │                     REAL-TIME INFRASTRUCTURE                     │   │
│  │  • WebSocket event streaming                                    │   │
│  │  • Real-time order book updates                                 │   │
│  │  • Live NAV calculations                                        │   │
│  │  • Push notifications for transactions                          │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │                     KUBERNETES NATIVE                            │   │
│  │  • Helm charts for all components                               │   │
│  │  • Horizontal Pod Autoscaling                                   │   │
│  │  • Service mesh integration (Istio)                             │   │
│  │  • GitOps deployment workflows                                  │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### Feature Set

#### Multi-Tenancy Architecture
```php
// Tenant-aware infrastructure
class TenantManager
{
    public function setCurrentTenant(Tenant $tenant): void;
    public function getCurrentTenant(): ?Tenant;
    public function runForTenant(Tenant $tenant, callable $callback): mixed;
}

// Database scoping
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where('tenant_id', TenantManager::getCurrentTenant()->id);
    }
}
```

#### Hardware Wallet Integration
```php
interface HardwareWalletInterface
{
    public function connect(DeviceType $device): HardwareWallet;
    public function getAccounts(HardwareWallet $wallet): array;
    public function signTransaction(HardwareWallet $wallet, Transaction $tx): SignedTransaction;
    public function verifyAddress(HardwareWallet $wallet, string $path): Address;
}

// Supported devices
enum DeviceType: string
{
    case LEDGER_NANO_S = 'ledger_nano_s';
    case LEDGER_NANO_X = 'ledger_nano_x';
    case TREZOR_ONE = 'trezor_one';
    case TREZOR_MODEL_T = 'trezor_model_t';
}
```

#### Multi-Signature Support
```php
class MultiSigWallet
{
    public function __construct(
        private array $signers,
        private int $requiredSignatures,
    ) {}

    public function initiateTransaction(Transaction $tx, Signer $initiator): PendingTx;
    public function addSignature(PendingTx $tx, Signer $signer, Signature $sig): void;
    public function canExecute(PendingTx $tx): bool;
    public function execute(PendingTx $tx): TransactionResult;
}
```

#### Real-Time Event Streaming
```php
// WebSocket channels
class OrderBookChannel implements PresenceChannel
{
    public function subscribe(string $tradingPair): void;

    public function onOrderPlaced(OrderPlaced $event): void
    {
        $this->broadcast('order.placed', $event->toArray());
    }

    public function onTradeExecuted(TradeExecuted $event): void
    {
        $this->broadcast('trade.executed', $event->toArray());
    }
}

// Client SDK
const orderBook = new FinAegisWebSocket();
orderBook.subscribe('BTC/USD', {
    onOrder: (order) => updateOrderBook(order),
    onTrade: (trade) => updateTrades(trade),
    onNAV: (nav) => updateNAV(nav),
});
```

### Success Metrics v2.0.0

| Metric | Target |
|--------|--------|
| Multi-tenant Support | Full isolation |
| Hardware Wallet Coverage | Ledger + Trezor |
| Real-time Latency | < 50ms |
| Kubernetes Deployment | One-click |
| Cross-chain Support | 5+ networks |

---

## Version 2.2.0 - Mobile Backend Infrastructure ✅ COMPLETED

**Release Date**: January 31, 2026
**GitHub Release**: https://github.com/FinAegis/core-banking-prototype-laravel/releases/tag/v2.2.0
**Theme**: Mobile-First Backend Services
**Next Step**: `finaegis-mobile` React Native app (separate repository)

### Delivered Features

| Feature | Status | PRs |
|---------|--------|-----|
| Mobile Device Management | ✅ Complete | #347 |
| ECDSA P-256 Biometric Auth | ✅ Complete | #347 |
| Push Notification Service | ✅ Complete | #347 |
| Session Management | ✅ Complete | #347 |
| Tenant-Aware Jobs | ✅ Complete | #350 |
| API Endpoints | ✅ Complete | #351 |
| Event Listeners | ✅ Complete | #352 |
| Comprehensive Tests | ✅ Complete | #355 |
| API Standardization | ✅ Complete | #356 |
| CI/CD Optimization | ✅ Complete | #357-359 |
| WebSocket Broadcasting | ✅ Complete | #360 |

### Overview

Complete backend infrastructure for Android/iOS mobile wallet application using **Expo (EAS)** that connects to the FinAegis Core Banking API. The mobile app frontend will provide standard wallet functionality including balance management, top-ups, transfers, and real-time notifications.

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    v2.2.0 MOBILE WALLET ARCHITECTURE                     │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  ┌───────────────────────────────────────────────────────────────────┐ │
│  │                     MOBILE APP (Expo/React Native)                 │ │
│  │  ┌─────────┐  ┌─────────┐  ┌─────────┐  ┌─────────┐             │ │
│  │  │ Wallet  │  │ Top-Up  │  │Transfer │  │ Trading │             │ │
│  │  │  Home   │  │ Screen  │  │ Screen  │  │ Screen  │             │ │
│  │  └─────────┘  └─────────┘  └─────────┘  └─────────┘             │ │
│  │  ┌─────────┐  ┌─────────┐  ┌─────────┐  ┌─────────┐             │ │
│  │  │  Cards  │  │ History │  │  KYC    │  │Settings │             │ │
│  │  │  Mgmt   │  │  View   │  │ Upload  │  │ Profile │             │ │
│  │  └─────────┘  └─────────┘  └─────────┘  └─────────┘             │ │
│  └───────────────────────────────────────────────────────────────────┘ │
│                              │                                          │
│  ┌───────────────────────────▼───────────────────────────────────────┐ │
│  │                     API LAYER (TypeScript SDK)                     │ │
│  │  • REST Client   • WebSocket Client   • Push Handler              │ │
│  └───────────────────────────────────────────────────────────────────┘ │
│                              │                                          │
│  ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─│─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ │
│                              ▼                                          │
│  ┌───────────────────────────────────────────────────────────────────┐ │
│  │                 BACKEND ENHANCEMENTS (Core Banking)                │ │
│  │  • Mobile Auth (Biometric)  • Push Notifications (FCM/APNS)       │ │
│  │  • Device Management        • WebSocket Broadcasting               │ │
│  └───────────────────────────────────────────────────────────────────┘ │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### Phase 1: Backend API Enhancements (2-3 weeks)

#### 1.1 Mobile Device Management
```php
// New endpoints for device registration
POST   /api/mobile/devices                    # Register device
DELETE /api/mobile/devices/{device_id}        # Unregister device
GET    /api/mobile/devices                    # List user devices

// Device model tracks:
- device_id (UUID)
- user_id (FK)
- platform (ios/android)
- push_token (FCM/APNS token)
- device_name
- app_version
- last_active_at
- biometric_enabled (boolean)
```

#### 1.2 Push Notification Infrastructure
```php
// Firebase Cloud Messaging (FCM) for Android
// Apple Push Notification Service (APNS) for iOS

// Notification types:
- transaction.received    # Incoming payment
- transaction.sent        # Outgoing payment confirmed
- transaction.failed      # Transaction failure
- balance.low             # Low balance alert
- kyc.status_changed      # KYC verification update
- security.login          # New device login
- price.alert             # Price movement alert (optional)
```

#### 1.3 Biometric Authentication
```php
// Device-bound authentication
POST   /api/mobile/auth/biometric/enable     # Enable biometric
POST   /api/mobile/auth/biometric/verify     # Verify biometric token
DELETE /api/mobile/auth/biometric/disable    # Disable biometric

// Flow:
1. User logs in with email/password
2. Prompts to enable biometric
3. Stores device-bound key in secure enclave
4. Future logins use biometric + device key
```

#### 1.4 WebSocket Broadcasting Activation
```php
// Enable Soketi for real-time updates
// Wire domain events to broadcasts:

AccountBalanceUpdated    → tenant.{id}.accounts
TransactionCompleted     → tenant.{id}.transactions
OrderPlaced/Matched      → tenant.{id}.exchange
```

### Phase 2: Mobile App Foundation (3-4 weeks)

#### 2.1 Technology Stack

| Layer | Technology |
|-------|------------|
| **Framework** | Expo SDK 52+ (React Native) |
| **Build Service** | EAS Build (Expo Application Services) |
| **State Management** | Zustand + React Query |
| **Navigation** | Expo Router (file-based) |
| **UI Components** | NativeWind (Tailwind for RN) + Expo UI |
| **Secure Storage** | expo-secure-store |
| **Biometrics** | expo-local-authentication |
| **Push Notifications** | expo-notifications + FCM/APNS |
| **WebSocket** | Socket.io or Pusher React Native |
| **Forms** | React Hook Form + Zod |
| **Charts** | Victory Native or react-native-charts-wrapper |

#### 2.2 App Screens

```
finaegis-mobile/
├── app/                          # Expo Router screens
│   ├── (auth)/                   # Auth group (unauthenticated)
│   │   ├── login.tsx
│   │   ├── register.tsx
│   │   ├── forgot-password.tsx
│   │   └── verify-2fa.tsx
│   ├── (tabs)/                   # Main app (authenticated)
│   │   ├── index.tsx             # Home/Dashboard
│   │   ├── wallet.tsx            # Wallet & Balances
│   │   ├── transactions.tsx      # Transaction History
│   │   ├── exchange.tsx          # Trading (optional Phase 2)
│   │   └── settings.tsx          # Settings & Profile
│   ├── topup/
│   │   ├── index.tsx             # Top-up methods
│   │   ├── bank-transfer.tsx     # Bank transfer instructions
│   │   └── card.tsx              # Card top-up (future)
│   ├── transfer/
│   │   ├── index.tsx             # Send money
│   │   ├── recipient.tsx         # Select recipient
│   │   ├── amount.tsx            # Enter amount
│   │   └── confirm.tsx           # Confirm & send
│   ├── receive/
│   │   └── index.tsx             # QR code & account details
│   ├── kyc/
│   │   ├── index.tsx             # KYC status
│   │   └── upload.tsx            # Document upload
│   └── _layout.tsx               # Root layout
├── components/                    # Shared components
│   ├── BalanceCard.tsx
│   ├── TransactionItem.tsx
│   ├── BiometricPrompt.tsx
│   └── ...
├── services/                      # API services
│   ├── api.ts                    # REST client
│   ├── websocket.ts              # WebSocket client
│   └── push.ts                   # Push notification handler
├── stores/                        # Zustand stores
│   ├── auth.ts
│   ├── wallet.ts
│   └── settings.ts
└── utils/                         # Utilities
    ├── formatters.ts
    ├── validators.ts
    └── crypto.ts
```

### Phase 3: Core Features Implementation (4-5 weeks)

#### 3.1 Authentication & Security

| Feature | Description |
|---------|-------------|
| Email/Password Login | Standard login with Sanctum tokens |
| 2FA Support | TOTP verification screen |
| Biometric Login | Face ID / Fingerprint after initial setup |
| Session Management | Automatic token refresh, logout on inactivity |
| Device Binding | Link biometric auth to specific device |

#### 3.2 Wallet & Balances

| Feature | Description |
|---------|-------------|
| Multi-Asset Dashboard | Show all asset balances (fiat, crypto) |
| Balance Refresh | Pull-to-refresh + real-time WebSocket updates |
| Asset Details | Tap asset for detailed view with mini-chart |
| Portfolio Value | Total value in user's preferred currency |

#### 3.3 Top-Up Methods

| Method | Implementation |
|--------|----------------|
| Bank Transfer | Display IBAN/account details for manual transfer |
| Custodian bank connectors | Bank connector adapters (e.g. Paysera, Deutsche Bank APIs) |
| Crypto Deposit | Show wallet address with QR code |
| Card Payment | Future: Stripe integration for card top-ups |

#### 3.4 Transfers & Payments

| Feature | Description |
|---------|-------------|
| P2P Transfer | Send to another FinAegis account |
| External Transfer | Bank transfers via custodian |
| QR Code Payments | Scan QR to pay, generate QR to receive |
| Transaction Confirmation | Biometric/PIN confirmation for sends |
| Transfer History | Filterable transaction list |

#### 3.5 Transaction History

| Feature | Description |
|---------|-------------|
| Infinite Scroll | Paginated history with lazy loading |
| Filters | By date, type, asset, status |
| Search | Search by reference, recipient, amount |
| Export | Download CSV/PDF statement |
| Real-time Updates | Push notification + list refresh |

### Phase 4: Advanced Features (3-4 weeks)

#### 4.1 KYC/Compliance

| Feature | Description |
|---------|-------------|
| KYC Status | Show current verification level |
| Document Upload | Camera/gallery for ID documents |
| Selfie Verification | Liveness check integration |
| Status Tracking | Push notification on approval/rejection |

#### 4.2 Notifications

| Feature | Description |
|---------|-------------|
| Push Notifications | FCM (Android) / APNS (iOS) |
| In-App Notifications | Notification center with history |
| Notification Preferences | User can toggle notification types |

### Success Metrics v2.2.0

| Metric | Target |
|--------|--------|
| App Store Rating | 4.5+ stars |
| Crash-Free Sessions | 99.5%+ |
| Cold Start Time | < 2 seconds |
| API Response Time | < 500ms (p95) |
| Push Delivery Rate | > 95% |
| Biometric Adoption | > 70% of users |
| Daily Active Users | Track baseline |

### Backend Changes Required (Core Banking)

| File/Feature | Changes |
|--------------|---------|
| `app/Models/MobileDevice.php` | New model for device tracking |
| `database/migrations/` | Mobile devices table |
| `app/Http/Controllers/Api/MobileController.php` | Device & biometric endpoints |
| `app/Services/PushNotificationService.php` | FCM/APNS integration |
| `config/broadcasting.php` | Soketi configuration |
| `app/Listeners/BroadcastEventListener.php` | Wire events to broadcasts |
| `.env.example` | Add FCM/APNS credentials |

### New Repository Structure

```
finaegis-mobile/
├── .github/
│   └── workflows/
│       ├── build-android.yml      # EAS build for Android
│       ├── build-ios.yml          # EAS build for iOS
│       └── test.yml               # Jest tests
├── app/                           # Expo Router pages
├── assets/                        # Images, fonts
├── components/                    # Reusable UI components
├── services/                      # API clients
├── stores/                        # State management
├── utils/                         # Helpers
├── app.json                       # Expo configuration
├── eas.json                       # EAS Build configuration
├── package.json
├── tsconfig.json
└── README.md
```

---

## Version 2.3.0 - Industry Leadership ✅ COMPLETED

**Released**: February 1, 2026
**Theme**: AI Framework & BaaS Foundation
**GitHub Release**: https://github.com/FinAegis/core-banking-prototype-laravel/releases/tag/v2.3.0

### Delivered Features

#### AI Framework Foundation ✅
- MCP Server implementation with Tool Registry
- LLM Orchestration Service (multi-provider support)
- Natural Language Processor Service
- Prompt Template Service
- Trading and Risk Assessment Workflows
- Human-in-the-Loop Approval Workflows
- AI Interaction Event Sourcing (Aggregate)

#### RegTech Foundation ✅
- Jurisdiction Configuration Service
- Regulatory Calendar Service
- RegTech Orchestration Service
- Filing Schedule and Regulatory Endpoint models

#### BaaS Configuration ✅
- Partner tier system (Starter, Growth, Enterprise)
- White-label branding configuration
- SDK generation settings
- Widget configuration
- Partner billing configuration
- Marketplace integration settings

### Deferred to v2.5.0
- Natural language transaction query API endpoints
- ML anomaly detection activities
- MiFID II / MiCA reporting modules
- Regulatory API adapters (FinCEN, ESMA, FCA, MAS)
- SDK generation implementation
- Embeddable widgets implementation
- Partner billing implementation

---

## UX/UI Roadmap

### Current State Assessment

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    CURRENT UI/UX INVENTORY                              │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  ADMIN PANEL (Filament 3.0)                                            │
│  ├── Account Management ............... ██████████ Complete            │
│  ├── Compliance Dashboard ............. ████████░░ 80%                 │
│  ├── Exchange Monitoring .............. ██████░░░░ 60%                 │
│  ├── Treasury Operations .............. ████░░░░░░ 40%                 │
│  └── Agent Protocol Admin ............. ██████░░░░ 60%                 │
│                                                                         │
│  PUBLIC WEBSITE                                                         │
│  ├── Landing Pages .................... ██████████ Complete            │
│  ├── Documentation .................... ████████░░ 80%                 │
│  └── API Playground ................... ░░░░░░░░░░ Not Started         │
│                                                                         │
│  API DOCUMENTATION (Swagger)                                            │
│  ├── Account API ...................... ██████████ Complete            │
│  ├── Exchange API ..................... ████████░░ 80%                 │
│  ├── Agent Protocol API ............... ██████░░░░ 60%                 │
│  └── Interactive Examples ............. ██░░░░░░░░ 20%                 │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### UX Improvements by Version

#### v1.2.0 - Operational Excellence
```
Priority UX Enhancements:
• Real-time transaction status indicators
• Compliance workflow progress visualization
• Enhanced error messages with recovery suggestions
• Dashboard widgets for key metrics
• Notification center with action items
```

#### v1.3.0 - Developer Experience
```
Developer-Focused UX:
• Interactive API playground with code generation
• Domain installation wizard
• Visual dependency graph explorer
• Configuration validation UI
• One-click demo environment
```

#### v2.0.0 - Professional Polish
```
Enterprise UX Features:
• Multi-tenant dashboard customization
• White-label theming engine
• Accessibility compliance (WCAG 2.1 AA)
• Mobile-responsive admin panel
• Dark mode across all interfaces
• Keyboard shortcuts for power users
```

---

## Risk Mitigation

### Technical Risks

| Risk | Probability | Impact | Mitigation |
|------|-------------|--------|------------|
| Breaking changes in modularity | Medium | High | Comprehensive integration tests |
| Performance regression | Low | High | Benchmark suite, load testing |
| Security vulnerabilities | Low | Critical | Regular security audits, bug bounty |
| Third-party dependency issues | Medium | Medium | Dependency pinning, alternatives |

### Organizational Risks

| Risk | Probability | Impact | Mitigation |
|------|-------------|--------|------------|
| Scope creep | High | Medium | Strict version boundaries |
| Resource constraints | Medium | High | Prioritization, community contributions |
| Market timing | Low | Medium | Continuous delivery model |

---

## Governance & Release Process

### Version Numbering

```
MAJOR.MINOR.PATCH

MAJOR: Breaking changes, significant architecture shifts
MINOR: New features, non-breaking enhancements
PATCH: Bug fixes, security updates, documentation
```

### Release Cadence

```
┌─────────────────────────────────────────────────────────────────────────┐
│                      RELEASE SCHEDULE                                   │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  MINOR RELEASES (1.x.0)                                                │
│  └── Every 8-12 weeks                                                  │
│                                                                         │
│  PATCH RELEASES (1.x.y)                                                │
│  └── As needed (security within 24-48 hours)                           │
│                                                                         │
│  MAJOR RELEASES (x.0.0)                                                │
│  └── Every 6-12 months                                                 │
│                                                                         │
│  LTS RELEASES                                                          │
│  └── Major versions receive 2 years of security support               │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### Branch Strategy

```
main ─────────●─────────●─────────●─────────●─────────→
              │         │         │         │
              ▼         ▼         ▼         ▼
           release/   release/   release/   release/
           v1.2.0     v1.3.0     v2.0.0     v2.1.0
              │         │         │         │
              ▼         ▼         ▼         ▼
            v1.2.0    v1.3.0    v2.0.0    v2.1.0
            (tag)     (tag)     (tag)     (tag)
```

---

## Summary

| Version | Theme | Key Deliverables | Status |
|---------|-------|------------------|--------|
| **v1.1.0** | Foundation Hardening | PHPStan L8, Test Coverage | ✅ Released 2026-01-11 |
| **v1.2.0** | Feature Completion | Agent Bridges, Yield Optimization | ✅ Released 2026-01-13 |
| **v1.3.0** | Platform Modularity | Domain Decoupling, Module System | ✅ Released 2026-01-25 |
| **v1.4.0** | Test Coverage Expansion | 319 Domain Tests, Security Hardening | ✅ Released 2026-01-27 |
| **v1.4.1** | Patch Release | Database Cache Connection Fix | ✅ Released 2026-01-27 |
| **v2.0.0** | Multi-Tenancy | Team-Based Isolation, 9 Phases | ✅ Released 2026-01-28 |
| **v2.1.0** | Security & Enterprise | Hardware Wallets, K8s, Security Hardening | ✅ Released 2026-01-30 |
| **v2.2.0** | Mobile Backend | Device Mgmt, Biometrics, Push Notifications, WebSocket | ✅ Released 2026-01-31 |
| **v2.3.0** | Industry Leadership | AI Framework, RegTech Foundation, BaaS Config | ✅ Released 2026-02-01 |
| **v2.4.0** | Privacy & Identity | Key Management, Privacy, Commerce, TrustCert | ✅ Released 2026-02-01 |
| **v2.5.0** | Mobile App Launch | Mobile Frontend (Expo/React Native), App Store Release | ✅ Released |
| **v2.6.0** | Privacy Layer & ERC-4337 | Merkle Trees, Smart Accounts, Delegated Proofs, Gas Station | ✅ Released 2026-02-02 |
| **v2.7.0** | Mobile Payment API | Payment Intents, Receipts, Passkey Auth, P2P Transfers | ✅ Released 2026-02-08 |
| **v2.8.0** | AI Query & RegTech | AI Transaction Queries, reporting modules modelled on MiFID II, MiCA and Travel Rule requirements | ✅ Released 2026-02-08 |
| **v2.9.0** | BaaS & Production Hardening | ML Anomaly Detection, BaaS Implementation, SDK Generation | ✅ Released 2026-02-10 |
| **v2.9.1** | Production Hardening | On-Chain SBT, snarkjs, AWS KMS, Azure Key Vault, Security Audit | ✅ Released 2026-02-10 |
| **v2.10.0** | Mobile API Compatibility | ~30 mobile-facing API endpoints, response envelope consistency, wallet/TrustCert/commerce/relayer mobile APIs | ✅ Released 2026-02-10 |
| **v3.0.0** | Cross-Chain & DeFi | CrossChain bridges (Wormhole/LayerZero/Axelar), DeFi protocols (Uniswap/Aave/Curve/Lido), cross-chain swaps, multi-chain portfolio | ✅ Released 2026-02-10 |
| **v3.1.0** | Consolidation & UI | Documentation refresh, Swagger coverage, website features, admin UI (15 domains), user UI, developer portal | ✅ Released 2026-02-11 |
| **v3.2.0** | Operational Hardening & Plugin Architecture | Module manifests, enable/disable, modular routes, admin API/UI, k6 tests, query middleware, open-source templates | ✅ Released 2026-02-11 |
| **v3.2.1** | Patch: GitLeaks & Dependencies | GitLeaks false positives fix, 14 dependency updates | ✅ Released 2026-02-12 |
| **v3.3.0** | Event Store & Observability | Event replay/rebuild, real-time dashboards, structured logging, deep health checks | ✅ Released 2026-02-12 |
| **v3.4.0** | API Maturity & DX | API versioning, rate limiting per tier, SDK auto-generation, OpenAPI 100% | ✅ Released 2026-02-12 |
| **v3.5.0** | Compliance Readiness Tooling | SOC 2 / PCI DSS readiness tooling (no certification is held), multi-region, GDPR tooling | ✅ Released 2026-02-12 |
| **v4.0.0** | Architecture Evolution | Event Store v2, GraphQL API, Plugin Marketplace | ✅ Released 2026-02-13 |
| **v4.1.0** | GraphQL Expansion | 6 new GraphQL domains (Treasury, Payment, Lending, Stablecoin, CrossChain, DeFi), event replay filters, projector health monitoring | ✅ Released 2026-02-13 |
| **v4.2.0** | Real-time Platform | GraphQL subscriptions (4 new), plugin hook system (17 hooks), example plugins, 8 core domain mutations | ✅ Released 2026-02-13 |
| **v4.3.0** | Developer Experience | 4 new GraphQL domains, dashboard widget plugin, CLI commands, GraphQL security hardening | ✅ Released 2026-02-13 |
| **v5.0.0** | Streaming Architecture | Event streaming (Redis Streams), live dashboard, notification system, API gateway, GraphQL schema expansion (33 domains) | ✅ Released 2026-02-13 |
| **v5.0.1** | Platform Hardening | GraphQL CQRS alignment (21 mutations), OpenAPI 100%, Plugin Marketplace UI, PHP 8.4 CI, 97 test conversions, doc refresh | ✅ Released 2026-02-13 |
| **v5.1.0** | Mobile API Completeness | 21 mobile endpoints, GraphQL 33-domain full coverage, blockchain models, CI hardening, axios CVE fix | ✅ Released 2026-02-16 |
| **v5.1.1** | Mobile App Landing Page | Landing page at `/app` with email signup, flaky Azure HSM test fix | ✅ Released 2026-02-16 |
| **v5.1.2** | Production Landing Page Fix | Standalone pre-compiled CSS for `/app` (CSP-compliant, Vite-independent) | ✅ Released 2026-02-16 |
| **v5.1.3** | Mobile API Compatibility | Auth response standardization, token refresh/logout-all endpoints, rate limiter fix | ✅ Released 2026-02-17 |
| **v5.1.4** | Refresh Token Mechanism | Proper access/refresh token pairs, token rotation, PHPStan fix, OpenAPI docs update | ✅ Released 2026-02-18 |
| **v5.1.5** | Dependency Cleanup & Deployment Config | l5-swagger 9→10 (swagger-php 6), PSR-4 plugin fix, `.env.production.example` for mobile backend, passkey test fix | ✅ Released 2026-02-21 |
| **v5.2.0** | X402 Protocol | HTTP 402 native micropayments (USDC on Base), payment gate middleware, AI agent payments, spending limits | ✅ Released 2026-02-19 |
| **v5.4.0** | KYC & Card-Issuing Adapters | Identity-verification adapter (e.g. Ondato API), sanctions-screening adapter (e.g. Chainalysis API), card-issuing integration adapter (e.g. Marqeta API), Firebase FCM v1 | ✅ Released 2026-02-21 |
| **v5.5.0** | Production Relayer & Card Webhooks | ERC-4337 Pimlico v2 integration, Marqeta webhook auth, platform hardening | ✅ Released 2026-02-21 |
| **v5.6.0** | RAILGUN Privacy Protocol | Node.js bridge to @railgun-community/wallet SDK, shield/unshield/transfer, 4-chain support (ETH/Polygon/Arbitrum/BSC) | ✅ Released 2026-02-28 |
| **v5.7.0** | Mobile Rewards & Security Hardening | Rewards domain (quests, XP/levels, shop, streaks), WebAuthn FIDO2 hardening, recent recipients, route aliases, 44 tests | ✅ Released 2026-02-28 |

---

## Version 2.4.0 - Privacy & Identity ✅ COMPLETED

**Released**: February 1, 2026
**Theme**: Privacy-Preserving Identity & Secure Key Management
**GitHub Release**: https://github.com/FinAegis/core-banking-prototype-laravel/releases/tag/v2.4.0

### Phase 1: Key Management Foundation ✅ COMPLETED

**PR #364 - Shamir's Secret Sharing**

| Component | Files | Status |
|-----------|-------|--------|
| Enums | `ShardType`, `ShardStatus` | ✅ |
| Value Objects | `KeyShard`, `ReconstructedKey` | ✅ |
| Services | `ShamirService`, `EncryptionService`, `KeyReconstructionService`, `ShardDistributionService` | ✅ |
| HSM | `DemoHsmProvider`, `HsmIntegrationService` | ✅ |
| Events | `KeyReconstructed`, `KeyShardsCreated`, `KeyShardsRotated`, `KeyReconstructionFailed` | ✅ |
| Models | `KeyShardRecord`, `KeyReconstructionLog`, `RecoveryBackup` | ✅ |
| Tests | 57 unit tests, 117 assertions | ✅ |

### Phase 2: Privacy Domain ✅ COMPLETE

**Scope**: Zero-Knowledge KYC, Privacy-Preserving Payments

| Component | Description | Status |
|-----------|-------------|--------|
| `ZkKycService` | Zero-knowledge KYC verification without exposing PII | ✅ |
| `SelectiveDisclosureService` | Prove claims without revealing full data | ✅ |
| `DemoZkProver` | Demo implementation of ZK proof generation | ✅ |
| `ProofOfInnocenceService` | RAILGUN-inspired compliance proofs | ✅ |
| Enums | `ProofType`, `PrivacyLevel` | ✅ |
| Value Objects | `ZkProof`, `SelectiveDisclosure` | ✅ |
| Events | `ZkKycVerified`, `ZkKycVerificationFailed`, `ProofOfInnocenceGenerated` | ✅ |
| Config | `config/privacy.php` with ZK, selective disclosure, POI settings | ✅ |
| Tests | 60 unit tests, 166 assertions | ✅ |

### Phase 3: Commerce Domain ✅ COMPLETE

**Scope**: On-Chain Credentials, Merchant Integration

| Component | Description | Status |
|-----------|-------------|--------|
| `SoulboundTokenService` | Non-transferable tokens for identity/credentials | ✅ |
| `MerchantOnboardingService` | KYC-verified merchant registration with state machine | ✅ |
| `PaymentAttestationService` | Cryptographic attestations for payments/transactions | ✅ |
| `CredentialIssuanceService` | W3C Verifiable Credentials issuance | ✅ |
| Enums | `TokenType`, `MerchantStatus`, `AttestationType`, `CredentialType` | ✅ |
| Value Objects | `SoulboundToken`, `PaymentAttestation`, `VerifiableCredential` | ✅ |
| Events | `SoulboundTokenIssued`, `MerchantOnboarded`, `PaymentAttested`, `CredentialIssued` | ✅ |
| Contracts | `TokenIssuerInterface`, `AttestationServiceInterface` | ✅ |
| Config | `config/commerce.php` with SBT, merchant, attestation settings | ✅ |
| Tests | 66 unit tests, 197 assertions | ✅ |

### Phase 4: TrustCert Domain (Complete ✅)

**Scope**: Verifiable Credentials, Certificate Management, Trust Framework

| Component | Description | Status |
|-----------|-------------|--------|
| **Enums** | | |
| `CertificateStatus` | Certificate lifecycle (pending, active, suspended, revoked, expired) | ✅ |
| `TrustLevel` | Trust levels (unknown, basic, verified, high, ultimate) | ✅ |
| `RevocationReason` | RFC 5280 revocation reasons | ✅ |
| `IssuerType` | Issuer types (root_ca, intermediate_ca, trusted_issuer, etc.) | ✅ |
| **Contracts** | | |
| `CertificateAuthorityInterface` | Certificate lifecycle operations | ✅ |
| `RevocationRegistryInterface` | Revocation list management | ✅ |
| `TrustFrameworkInterface` | Trust framework operations | ✅ |
| **Value Objects** | | |
| `Certificate` | Digital certificate representation | ✅ |
| `RevocationEntry` | Revocation registry entry | ✅ |
| `TrustedIssuer` | Issuer in trust framework | ✅ |
| `TrustChain` | Chain of trust validation | ✅ |
| **Services** | | |
| `CertificateAuthorityService` | Internal CA for credential signing | ✅ |
| `VerifiableCredentialService` | W3C VC standard implementation | ✅ |
| `RevocationRegistryService` | Credential revocation tracking (StatusList2021) | ✅ |
| `TrustFrameworkService` | Multi-issuer trust management | ✅ |
| **Events** | | |
| `CertificateIssued` | Certificate issuance event | ✅ |
| `CertificateRevoked` | Certificate revocation event | ✅ |
| `CredentialRevoked` | Credential revocation event | ✅ |
| `IssuerRegistered` | Issuer registration event | ✅ |
| `TrustLevelChanged` | Trust level change event | ✅ |
| **Config** | | |
| `config/trustcert.php` | CA, credentials, revocation, trust framework settings | ✅ |
| **Tests** | | |
| Unit Tests | 111 tests, 334 assertions | ✅ |

---

## Version 2.5.0 - Mobile App Launch ✅ COMPLETED

**Target**: Q1 2026
**Theme**: Consumer-Ready Mobile Experience
**Repository**: `finaegis-mobile` (Expo/React Native)

### Backend Ready ✅

The following backend features are complete and ready for mobile integration:

| Domain | Features | Status |
|--------|----------|--------|
| **Mobile** (v2.2.0) | Device registration, Biometric auth, Push notifications, Sessions | ✅ |
| **KeyManagement** (v2.4.0) | Shamir sharding, Key reconstruction | ✅ |
| **Privacy** (v2.4.0) | ZK-KYC, Selective disclosure, Proof of Innocence | ✅ |
| **Commerce** (v2.4.0) | Soulbound tokens, Merchant onboarding, Attestations | ✅ |
| **TrustCert** (v2.4.0) | Verifiable credentials, Certificate authority | ✅ |

### NEW Backend Domains (v2.5.0)

Based on mobile architecture review, the following new backend domains are required:

#### Phase 1: Card Issuance Domain 🆕

**Purpose**: Virtual cards are planned, to be issued by a licensed card-issuing partner. Availability is subject to partner approval and jurisdiction.

| Component | Description | Status |
|-----------|-------------|--------|
| `CardProvisioningService` | Mobile-wallet push provisioning (planned, subject to the card-issuing partner's approval) | 🚧 |
| `CardLifecycleService` | Card freeze, cancel, replace operations | 🚧 |
| `JitFundingService` | Just-in-Time authorization (< 2s latency) | 🚧 |
| `MarqetaAdapter` | Marqeta card issuer integration | 🚧 |
| `LithicAdapter` | Lithic card issuer integration | 🚧 |
| `StripeIssuingAdapter` | Stripe Issuing integration | 🚧 |
| `AuthorizationWebhook` | Real-time card authorization decisions | 🚧 |
| Database | `virtual_cards`, `card_authorizations`, `card_settlements` | 🚧 |

**API Endpoints**:
```
POST   /api/v1/cards/provision          # Add to mobile wallet
GET    /api/v1/cards                    # List user cards
POST   /api/v1/cards/{id}/freeze        # Freeze card
DELETE /api/v1/cards/{id}/freeze        # Unfreeze card
POST   /api/webhooks/card-issuer/auth   # JIT funding webhook
```

#### Phase 2: Gas Relayer Domain 🆕

**Purpose**: Enable users to send stablecoins without needing ETH/MATIC for gas.

| Component | Description | Status |
|-----------|-------------|--------|
| `GasStationService` | Meta-transaction relayer | 🚧 |
| `PaymasterService` | ERC-4337 paymaster implementation | 🚧 |
| `BundlerService` | UserOperation bundling and submission | 🚧 |
| `FeeCalculationService` | Convert gas cost to stablecoin fee | 🚧 |
| Database | `sponsored_transactions`, `gas_refunds` | 🚧 |
| Config | `config/relayer.php` | 🚧 |

**API Endpoints**:
```
POST   /api/v1/relayer/sponsor          # Submit meta-transaction
POST   /api/v1/relayer/estimate         # Estimate gas fee in USDC
GET    /api/v1/relayer/networks         # Supported networks
```

#### Phase 3: TrustCert Presentation 🆕

**Purpose**: Enable QR code / Deep Link verification of TrustCert credentials.

| Component | Description | Status |
|-----------|-------------|--------|
| `PresentationController` | Generate verifiable presentations | 🚧 |
| `QrCodeService` | QR code generation for certificates | 🚧 |
| `DeepLinkService` | Deep link handling for verification | 🚧 |

**API Endpoints**:
```
POST   /api/v1/trustcert/{id}/present   # Generate presentation
GET    /api/v1/trustcert/verify/{token} # Verify presentation
```

### Mobile App Development (Separate Repository)

| Phase | Description | Status |
|-------|-------------|--------|
| **Foundation** | Expo project, navigation, auth flow | 🚧 |
| **Wallet** | Balance display, send/receive, QR codes | 🚧 |
| **Card Payments** | Adding cards to mobile wallets is planned, subject to the card-issuing partner's approval. | 🚧 |
| **Gas Abstraction** | Stablecoin-only transactions | 🚧 |
| **Privacy** | Shield/unshield (native ZK prover) | 🚧 |
| **TrustCert** | Certificate application, verification | 🚧 |
| **Launch** | TestFlight, Play Console, App Store release | 🚧 |

### Mobile Native Modules Required

| Module | Purpose | Technology |
|--------|---------|------------|
| `@finaegis/react-native-zk-prover` | ZK proof generation | Rust via JSI |
| `@finaegis/react-native-wallet-provisioning` | Mobile-wallet provisioning (planned) | Native (Swift/Kotlin) |
| `expo-secure-store` | Secure key storage | Native Keychain/Keystore |
| `expo-local-authentication` | Biometric auth | Native |

### Documentation
- [Mobile App Specification](archive/MOBILE_APP_SPECIFICATION.md) - Archived v2.5.0 design record
- [Backend Upgrade Plan](archive/BACKEND_UPGRADE_PLAN_v2.4.md) - API integration guide (archived — COMPLETED)

---

## Version 2.6.0 - Privacy Layer & ERC-4337 Relayer ✅ COMPLETED

**Release Date**: February 2, 2026
**Theme**: Mobile Backend Privacy & Account Abstraction

### Achievements

| Category | Deliverables |
|----------|--------------|
| Privacy Domain | Merkle Trees, Delegated Proofs, SRS Manifest |
| Relayer Domain | Smart Accounts, Gas Station, UserOp Signing |
| Security | Biometric JWT, HSM ECDSA, Balance Checking |
| Quality | Security audit hardening, comprehensive tests |

### Delivered Features
- **MerkleTreeService** - Real-time privacy pool state synchronization
- **DelegatedProofService** - Server-side ZK proof generation for mobile
- **SrsManifestService** - ZK circuit SRS file management
- **SmartAccountService** - ERC-4337 smart account deployment
- **GasStationService** - Enhanced with initCode support
- **UserOperationSigningService** - Auth shard signing with biometric verification
- **BiometricJWTService** - JWT token verification for UserOp signing
- **WalletBalanceService** - Balance checking

---

## Version 2.7.0 - Mobile Payment API & Enhanced Authentication ✅ COMPLETED

**Release Date**: February 8, 2026
**Theme**: Complete Mobile Payment Infrastructure

### Achievements

| Category | Deliverables |
|----------|--------------|
| MobilePayment Domain | Payment Intents, Receipts, Activity Feed, Network Status |
| Authentication | WebAuthn/Passkey challenge-response endpoints |
| Wallet | P2P transfer helpers (address validation, name resolution, fee quotes) |
| TrustCert | Certificate details and PDF export for mobile |
| Security | Response shape alignment, race condition fixes, idempotency |
| Tests | 17 WalletTransfer + 10 Passkey + 78 MobilePayment tests |

### Delivered Features

#### MobilePayment Domain (NEW - 10 PRs)
- **PaymentIntentService** - Full payment lifecycle with state machine
- **ReceiptService** - Shareable receipts with Redis caching and share URLs
- **ActivityFeedService** - Cursor-paginated feed with type filters
- **ReceiveAddressService** - Deposit address generation per network/asset
- **NetworkAvailabilityService** - Real-time network status
- **FeeEstimationService** - Gas cost estimation with shield surcharges
- **CertificateExportService** - Mobile-spec certificate details and PDF export

#### Authentication
- **PasskeyAuthenticationService** - WebAuthn/FIDO2 with ECDSA P-256 verification
- Passkey registration and credential management on MobileDevice model

#### Wallet P2P Transfer
- **WalletTransferService** - Address validation, ENS/SNS resolution, fee quoting
- Base58 address validation for Solana and Tron networks

### API Endpoints (v2.7.0)

| Category | Endpoints |
|----------|-----------|
| Payment Intents | `POST /v1/payments/intents`, `GET /{id}`, `POST /{id}/submit`, `POST /{id}/cancel` |
| Activity Feed | `GET /v1/activity` |
| Transactions | `GET /v1/transactions/{txId}`, `POST /{txId}/receipt` |
| Wallet | `GET /v1/wallet/receive`, `GET /v1/wallet/validate-address`, `POST /v1/wallet/resolve-name`, `POST /v1/wallet/quote` |
| Network | `GET /v1/networks/status` |
| Passkey | `POST /v1/auth/passkey/challenge`, `POST /v1/auth/passkey/authenticate` |
| TrustCert | `GET /v1/trustcert/{certId}/certificate`, `POST /{certId}/export-pdf` |

---

## Version 2.8.0 - AI Query & Regulatory Technology ✅ COMPLETED

**Release Date**: February 8, 2026
**Theme**: AI-Powered Queries + Multi-Jurisdiction RegTech

### Delivered Features

| Feature | Status | PRs |
|---------|--------|-----|
| AI Transaction Query Tools | ✅ Complete | #397 |
| AI Query API Endpoints | ✅ Complete | #398 |
| Report-format adapters modelled on FinCEN, ESMA, FCA and MAS schemas (no live regulator connectivity) | ✅ Complete | #399 |
| Reporting and data-exchange modules modelled on MiFID II, MiCA and Travel Rule requirements + API | ✅ Complete | #400 |

### AI Query Endpoints

| Component | Description | Status |
|-----------|-------------|--------|
| `TransactionQueryTool` | Natural language transaction queries | ✅ |
| `BalanceQueryTool` | Multi-currency balance aggregation | ✅ |
| `PatternAnalysisTool` | Spending pattern detection | ✅ |
| API Endpoints | `/api/ai/query/transactions`, `/balances`, `/patterns` | ✅ |
| MCP Tools | Model Context Protocol integration | ✅ |

### RegTech Adapters & Services

| Component | Description | Status |
|-----------|-------------|--------|
| `FinCENAdapter` | US BSA E-Filing (CTR, SAR, CMIR, FBAR) | ✅ |
| `ESMAAdapter` | EU FIRDS/TREM (MiFID, EMIR, SFTR) | ✅ |
| `FCAAdapter` | UK Gabriel (MiFID, REP-CRIM, SUP16) | ✅ |
| `MASAdapter` | SG eServices Gateway (MAS Returns, STR) | ✅ |
| `MifidReportingService` | Transaction reporting (RTS 25), best execution (RTS 27/28) | ✅ |
| `MicaComplianceService` | MiCA whitepaper/reserve data checks (modelled on MiCA requirements) | ✅ |
| `TravelRuleService` | FATF Rec 16, jurisdiction thresholds | ✅ |
| RegTech API | 11 endpoints under `/api/regtech` | ✅ |

### Scope Decisions

| Item | Decision |
|------|----------|
| ML Anomaly Detection | Deferred to v2.9.0 (requires behavioral profiling DB schema) |
| BaaS Implementation | Deferred to v2.9.0 (SDK generation + partner metering) |
| Production Hardening | Deferred to v2.9.0 (smart contracts, ZK circuits, HSM) |

---

## Version 2.9.0 - BaaS & Production Hardening ✅ RELEASED

**Release Date**: February 10, 2026
**Theme**: Banking-as-a-Service + Operational Hardening

### Phase 1: ML Anomaly Detection ✅ COMPLETE

| Component | Description | Status |
|-----------|-------------|--------|
| `StatisticalAnomalyActivity` | Z-score, IQR-based detection | ✅ |
| `BehavioralProfileActivity` | User baseline comparison | ✅ |
| `VelocityAnomalyActivity` | Transaction frequency analysis | ✅ |
| `GeolocationAnomalyActivity` | Location-based anomalies | ✅ |
| Database | `user_behavioral_profiles`, `anomaly_detections` | ✅ |

### Phase 2: BaaS Implementation ✅ COMPLETE

| Component | Description | Status | PR |
|-----------|-------------|--------|-----|
| `PartnerUsageMeteringService` | API usage tracking + auth middleware | ✅ | #429 |
| `PartnerBillingService` | Invoice generation with overage + discounts | ✅ | #430 |
| `SdkGeneratorService` | Auto-generate TypeScript, Python, Java, Go, PHP SDKs | ✅ | #431 |
| `EmbeddableWidgetService` | Payment, Checkout, Balance, Transfer, Account widgets | ✅ | #432 |
| `PartnerMarketplaceService` | Integration connectors + `PartnerIntegration` model | ✅ | #433 |
| Partner API Controllers | 5 controllers, 26 endpoints under `/api/partner/v1` | ✅ | #434 |
| Integration Tests | End-to-end BaaS workflow tests | ✅ | #435 |

### Phase 3: Production Hardening ✅ COMPLETE (v2.9.1)

| Component | Description | Status | PR |
|-----------|-------------|--------|-----|
| On-Chain SBT | ERC-5192 Soulbound Token on Polygon via JSON-RPC | ✅ | #441 |
| ZK Circuits | SnarkjsProverService, PoseidonHasher, ProductionMerkleTreeService | ✅ | #442 |
| HSM Providers | AWS KMS + Azure Key Vault providers with HsmProviderFactory | ✅ | #443 |
| Security Audit | `php artisan security:audit` with 8 OWASP checks | ✅ | #444 |

---

## Version 2.9.1 - Production Hardening ✅ RELEASED

**Release Date**: February 10, 2026
**Theme**: Non-demo implementations for smart contracts, ZK circuits, HSM, and security

### Delivered

| Feature | Description | PR |
|---------|-------------|-----|
| On-Chain SBT | ERC-5192 Soulbound Token minting/revoking on Polygon, opt-in via config | #441 |
| snarkjs Integration | SnarkjsProverService wraps CLI for ZK proof generation, PoseidonHasher for Merkle hashing | #442 |
| AWS KMS & Azure Key Vault | AwsKmsHsmProvider + AzureKeyVaultHsmProvider implementing HsmProviderInterface | #443 |
| Security Audit Tooling | `php artisan security:audit` command with 8 OWASP Top 10 automated checks | #444 |

---

## Version 2.10.0 - Mobile API Compatibility ✅ RELEASED

**Release Date**: February 10, 2026
**Theme**: Mobile-Facing API Endpoints & Response Consistency

### Delivered Features

| Feature | Description | Status |
|---------|-------------|--------|
| Mobile Commerce API | Merchant listings, QR code parsing/generation, payment requests, payment processing | ✅ |
| Mobile Relayer API | Relayer status, gas estimation, UserOp building/submission/tracking, paymaster data | ✅ |
| Mobile Wallet API | Token list, balances, addresses, wallet state, transaction history, send flow | ✅ |
| Mobile TrustCert API | Trust level status, requirements, limits, certificate application CRUD | ✅ |
| Auth Compatibility | Response envelope wrapping, /auth/me alias, account deletion, passkey registration | ✅ |
| CORS Headers | X-Client-Platform and X-Client-Version headers allowed | ✅ |
| Handover Documentation | Mobile API compatibility handover document (docs/MOBILE_API_COMPATIBILITY.md) | ✅ |

### Summary

Adds approximately 30 new mobile-facing API endpoints across wallet, TrustCert, commerce, and relayer domains. Ensures response envelope consistency (`{ success, data }`) for mobile client consumption. Includes comprehensive handover documentation for frontend integration.

---

## Version 3.0.0 - Cross-Chain & DeFi ✅ COMPLETED

**Release Date**: February 10, 2026
**GitHub Release**: https://github.com/FinAegis/core-banking-prototype-laravel/releases/tag/v3.0.0
**Theme**: Cross-Chain Bridges & DeFi Protocol Integration

### Delivered Features

| Feature | Status | PRs |
|---------|--------|-----|
| CrossChain Domain (Bridge Protocols) | ✅ Complete | #454 |
| DeFi Domain (DEX & Lending Connectors) | ✅ Complete | #454 |
| Code Review Fixes | ✅ Complete | #455 |

### CrossChain Domain

| Component | Description | Status |
|-----------|-------------|--------|
| `BridgeOrchestratorService` | Multi-provider bridge orchestration (Wormhole, LayerZero, Axelar) | ✅ |
| `BridgeFeeComparisonService` | Cross-provider fee/time comparison with weighted ranking | ✅ |
| `CrossChainAssetRegistryService` | Token address mapping across 9 chains | ✅ |
| `BridgeTransactionTracker` | Cache-based bridge transaction lifecycle tracking | ✅ |
| `CrossChainSwapService` | Atomic cross-chain swaps (bridge + swap in optimal order) | ✅ |
| `CrossChainSwapSaga` | Compensation-based saga for bridge+swap failure recovery | ✅ |
| `CrossChainYieldService` | Cross-chain DeFi protocol rate lookup with bridge cost analysis | ✅ |
| `MultiChainPortfolioService` | Aggregated portfolio across all chains with DeFi positions | ✅ |

### DeFi Domain

| Component | Description | Status |
|-----------|-------------|--------|
| `UniswapV3Connector` | Multi-fee-tier swaps, L2 gas optimization, price impact estimation | ✅ |
| `AaveV3Connector` | Supply/borrow/repay/withdraw with market data and health factor | ✅ |
| `CurveConnector` | Stablecoin-optimized swaps with lower fees (0.04%) | ✅ |
| `LidoConnector` | ETH staking with stETH derivatives and withdrawal queue | ✅ |
| `SwapAggregatorService` | Multi-DEX quote aggregation with best-price routing | ✅ |
| `SwapRouterService` | Optimal route selection across DEXs with price impact validation | ✅ |
| `FlashLoanService` | Aave V3 flash loan orchestration with 0.05% fee | ✅ |
| `DeFiPortfolioService` | Aggregated portfolio with protocol/chain/type breakdowns | ✅ |
| `DeFiPositionTrackerService` | DeFi position tracking with health factor monitoring | ✅ |

### API Endpoints (v3.0.0)

| Category | Endpoints |
|----------|-----------|
| CrossChain | `GET /chains`, `POST /bridge/quote`, `POST /bridge/initiate`, `GET /bridge/{id}/status`, `POST /swap/quote`, `POST /swap/execute` |
| DeFi | `GET /protocols`, `POST /swap/quote`, `POST /swap/execute`, `GET /lending/markets`, `GET /portfolio`, `GET /positions`, `POST /staking/stake`, `GET /yield/best` |

---

## Version 3.1.0 - Consolidation, Documentation & UI Completeness ✅ COMPLETED

**Target**: February 2026
**Theme**: Consolidation, Documentation & UI Completeness

### Context

After 18 releases (v1.1.0 → v3.0.0), the platform has grown to 41 domains, 266+ services, 167 controllers, and 1,150+ routes. v3.1.0 focuses on filling gaps in documentation, admin UI, user-facing UI, and internal docs to match the feature set.

### Plan: 8 Phases

| Phase | Description | Status | PR |
|-------|-------------|--------|-----|
| 1. Internal Docs & Housekeeping | VERSION_ROADMAP, ARCHITECTURAL_ROADMAP, Serena memories, git hygiene | ✅ | #456 |
| 2. Swagger/OpenAPI Documentation | Fix L5-Swagger config, add @OA annotations to undocumented controllers | ✅ | #457, #458 |
| 3. Website Feature Pages | Landing page update, 7 new feature pages for v2.0+ features | ✅ | #459 |
| 4. Developer Portal | Update all 6 developer portal pages with v2.0+ API areas | ✅ | #460, #461 |
| 5. Admin UI Phase 1 | Filament resources for CrossChain, DeFi, RegTech, Fraud, Wallet, Treasury, Lending | ✅ | #462 |
| 6. Admin UI Phase 2 | Filament resources for Privacy, Commerce, TrustCert, KeyMgmt, Relayer, MobilePayment, Mobile, Partner | ✅ | #463 |
| 7. User UI | Blade views for cross-chain, DeFi, privacy, trust certificates | ✅ | #464 |
| 8. Quality & Forward Planning | CHANGELOG, roadmap update, Serena memory updates | ✅ | #465 |

### Deliverables Summary

| Category | Count | Details |
|----------|-------|---------|
| Swagger Annotations | ~80 routes | CrossChain, DeFi, RegTech, MobilePayment, Partner, AI controllers |
| Website Feature Pages | 7 new | crosschain-defi, privacy-identity, mobile-payments, regtech, baas, ai, multi-tenancy |
| Developer Portal Pages | 6 updated | index, api-docs, examples, sdks, webhooks, postman |
| Filament Admin Resources | 15 new | Covering 15 previously-unrepresented domains |
| User-Facing Views | 4 new | crosschain, defi, privacy, trustcert |
| New Eloquent Models | 3 | BridgeTransaction, DeFiPosition, Certificate |
| New Migrations | 3 | bridge_transactions, defi_positions, certificates |

---

## v3.2.0 — Operational Hardening & Plugin Architecture ✅ COMPLETED

**Released**: February 11, 2026
**Theme**: Open-Source Readiness, Plugin System, Performance

### Delivered (6 Phases, PRs #466-#470)

| Phase | Branch | Deliverables |
|-------|--------|-------------|
| 1 | `feature/v3.2.0-module-manifests` | 12 new module.json manifests, enable/disable commands, config/modules.php |
| 2 | `feature/v3.2.0-modular-routes` | ModuleRouteLoader, 24 per-domain route files, api.php reduced from 1,646 to ~240 lines |
| 3 | `feature/v3.2.0-module-admin` | ModuleController REST API, Filament Modules page, ModuleHealthWidget |
| 4 | `feature/v3.2.0-performance` | k6 load tests (smoke/load/stress), QueryPerformanceMiddleware, performance:report command |
| 5 | `feature/v3.2.0-open-source` | Dependabot, issue/PR templates, SPDX headers, README/CONTRIBUTING updates |
| 6 | `chore/v3.2.0-release` | Integration tests, CHANGELOG, release documentation |

---

## v3.3.0 — Event Store Optimization & Observability ✅ COMPLETED

**Released**: February 12, 2026
**Theme**: Production Operations Tooling

### Delivered (6 Phases, PRs #493-#498)

| Phase | Branch | Deliverables |
|-------|--------|-------------|
| 1 | `feature/v3.3.0-event-store-commands` | EventStoreService, event:stats/replay/rebuild commands, snapshot:cleanup |
| 2 | `feature/v3.3.0-observability-dashboards` | EventStoreDashboard Filament page, 4 widgets, MonitoringMetricsUpdated broadcast |
| 3 | `feature/v3.3.0-structured-logging` | StructuredJsonFormatter, StructuredLoggingMiddleware, LogsWithDomainContext trait |
| 4 | `feature/v3.3.0-deep-health-checks` | EventStoreHealthCheck service, checkDeep/checkDomain on HealthChecker, --deep flag, DomainHealthWidget |
| 5 | `feature/v3.3.0-event-store-partitioning` | EventArchivalService, event:archive/compact commands, archived_events table, event-store config |
| 6 | `feature/v3.3.0-release` | 3 integration test suites, CHANGELOG, documentation updates |

---

## v3.4.0 — API Maturity & Developer Experience ✅ COMPLETED

**Released**: February 12, 2026
**Theme**: API Polish & SDK Ecosystem

### Delivered (PRs #499-#510)

| Feature | Status | Description |
|---------|--------|-------------|
| Formal API Versioning | ✅ | v1/v2/v3 strategy with deprecation headers and sunset dates |
| Rate Limiting per Tier | ✅ | Partner tier-based rate limiting (Starter/Growth/Enterprise) |
| SDK Auto-Generation CI | ✅ | Automated SDK builds on release (TypeScript, Python, Go) |
| OpenAPI 143+ Endpoints | ✅ | Swagger annotations for 143+ endpoints across all domains |

---

## v3.5.0 — Compliance Readiness Tooling (no certification held) ✅ COMPLETED

**Released**: February 13, 2026
**Theme**: Enterprise Compliance & Security

### Delivered (4 Phases, PRs #511-#516)

| Feature | Status | Description |
|---------|--------|-------------|
| SOC 2 Type II Preparation | ✅ | Audit trail, access controls, evidence collection, 14 control families |
| PCI DSS Readiness | ✅ | Cardholder data isolation, encryption, 12 requirement assessments |
| Multi-Region Deployment | ✅ | Geographic distribution, data residency, region health monitoring |
| GDPR Enhanced Tooling | ✅ | Article 30 ROPA, DPIA, breach notification, consent v2, retention policies |

---

## v4.0.0 — Architecture Evolution ✅ COMPLETED

**Released**: February 13, 2026
**Theme**: Event Store v2, GraphQL API, Plugin Marketplace

### Delivered (7 Phases, PRs #517-#523)

| Feature | Status | Description |
|---------|--------|-------------|
| Event Store v2 — Domain Tables | ✅ | EventRouter for namespace-based domain table routing (21 domains) |
| Event Store v2 — Migration Tooling | ✅ | Batch migration from shared to domain tables with validation |
| Event Store v2 — Versioning & Upcasting | ✅ | Schema evolution with chained upcasters (v1→v2→v3) |
| GraphQL API — Foundation | ✅ | Lighthouse-PHP integration, Account domain, custom @tenant directive |
| GraphQL API — Core Domains | ✅ | Wallet, Exchange, Compliance schemas, DataLoaders, subscriptions |
| Plugin Marketplace — Foundation | ✅ | PluginManager, dependency resolver, 6 Artisan commands, scaffold generator |
| Plugin Marketplace — Sandboxing | ✅ | Permission system, security scanner, marketplace API, Filament admin |

---

## v4.1.0 — GraphQL Expansion + Platform Hardening ✅ COMPLETED

**Released**: February 13, 2026
**Theme**: GraphQL Coverage Expansion, Event Replay Filtering, Projector Health Monitoring

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| GraphQL — Treasury Domain | ✅ | AssetAllocation type, portfolio queries, createPortfolio/rebalancePortfolio mutations |
| GraphQL — Payment Domain | ✅ | PaymentTransaction type, payment queries, initiatePayment mutation |
| GraphQL — Lending Domain | ✅ | LoanApplication type, loan queries, applyForLoan/approveLoan mutations |
| GraphQL — Stablecoin Domain | ✅ | StablecoinReserve type, reserve queries, mintStablecoin/redeemStablecoin mutations |
| GraphQL — CrossChain Domain | ✅ | BridgeTransaction type, bridge queries, initiateBridgeTransfer mutation |
| GraphQL — DeFi Domain | ✅ | DeFiPosition type, position queries, openPosition/closePosition mutations |
| Event Replay Filtering | ✅ | --event-type and --aggregate-id filter options for selective replay |
| Projector Health Monitoring | ✅ | ProjectorHealthService, projector:health command, REST endpoint |
| Integration Tests | ✅ | 8 test files covering all new GraphQL domains, event replay, projector health |

**GraphQL Coverage**: 10/41 domains (up from 4/41 in v4.0.0)

---

## v4.2.0 — Real-time Platform + Plugin Ecosystem ✅ COMPLETED

**Released**: February 13, 2026
**Theme**: Real-time Subscriptions, Plugin Hook System, Core Mutations

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| GraphQL Subscriptions | ✅ | 4 new subscriptions (orderMatched, portfolioRebalanced, paymentStatusChanged, bridgeTransferCompleted) |
| Plugin Hook System | ✅ | PluginHookInterface contract, PluginHookManager with priority dispatch, 17 hook points |
| Example Plugins | ✅ | Webhook Notifier (HMAC-signed HTTP webhooks), Audit Exporter (JSON/CSV export) |
| Core Domain Mutations | ✅ | 8 new mutations: freeze/unfreeze account, create wallet, transfer funds, place/cancel order, submit KYC, trigger AML |

---

## v4.3.0 — Developer Experience + Extended GraphQL ✅ COMPLETED

**Released**: February 13, 2026
**Theme**: Developer Tools, GraphQL Security, Extended Domain Coverage

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| GraphQL — Fraud Domain | ✅ | FraudCase type, queries, escalateFraudCase mutation |
| GraphQL — Mobile Domain | ✅ | MobileDevice type, device queries |
| GraphQL — MobilePayment Domain | ✅ | PaymentIntent type, queries, createPaymentIntent mutation |
| GraphQL — TrustCert Domain | ✅ | Certificate type, queries |
| Dashboard Widget Plugin | ✅ | Filament StatsOverviewWidget with cached domain health counts |
| CLI Commands | ✅ | graphql:schema-check, plugin:verify, domain:status |
| GraphQL Security | ✅ | Rate limiting middleware, query cost analysis, introspection control |

**GraphQL Coverage**: 14/41 domains (up from 10/41 in v4.1.0; later expanded to 33/41 in v5.0.0)

---

## v5.0.0 — Streaming Architecture + API Gateway (MAJOR) ✅ COMPLETED

**Released**: February 13, 2026
**Theme**: Event Streaming, Live Dashboard, Notification System, API Gateway

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| Event Streaming Foundation | ✅ | EventStreamPublisher (Redis Streams XADD, batch publish, MAXLEN trimming), EventStreamConsumer (XREADGROUP, XACK, XAUTOCLAIM, consumer groups) |
| Event Streaming Config | ✅ | 15 domain stream mappings, retention policy, consumer group settings |
| Event Stream Monitor | ✅ | `event-stream:monitor` command with --domain filter and --json output |
| Live Dashboard | ✅ | LiveMetricsService (domain health, event throughput, stream status, projector lag), 5 REST endpoints |
| Notification System | ✅ | Multi-channel (email, push, in-app, webhook, SMS), pluggable handlers, batch queue/flush, 7 event triggers |
| API Gateway | ✅ | ApiGatewayMiddleware with X-Request-Id tracing, timing, version headers |
| GraphQL Schema Expansion | ✅ | 10 new domain schemas (Custodian, KeyManagement, Banking, Commerce, Asset, RegTech, AI, Governance, Privacy, Relayer), bringing total to 24 domains; later expanded to 33 domains with AgentProtocol, Basket, Batch, CardIssuance, Cgo, FinancialInstitution, Product, Regulatory, User |
| Tests | ✅ | 29+ new tests across 6+ test files |

### Breaking Changes
- **MAJOR version**: Introduces streaming architecture patterns
- Redis Streams dependency for event streaming (requires Redis 5.0+)

---

## v5.0.1 — Platform Hardening + Documentation Refresh ✅ COMPLETED

**Released**: February 13, 2026
**Theme**: GraphQL CQRS Alignment, OpenAPI Coverage, DX Improvements, Documentation Accuracy

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| GraphQL CQRS Alignment | ✅ | All 21 GraphQL mutations refactored from direct Eloquent to WorkflowStub/Service patterns |
| OpenAPI 100% Coverage | ✅ | `@OA` annotations added to 52 remaining controllers (143+ total endpoints) |
| Plugin Marketplace UI | ✅ | Filament admin page with search, filter, enable/disable, security scan |
| PHP 8.4 CI Upgrade | ✅ | 10 workflow files + composer.json updated from PHP 8.3 to 8.4 |
| Structural Test Conversion | ✅ | 97 test files converted from class_exists stubs to ReflectionClass assertions |
| Documentation Refresh | ✅ | 12+ docs files updated, GraphQL count 14→24→33 across docs |
| Website Updates | ✅ | Sub-products, SDKs, feature pages, prototype disclaimers |

---

## v5.1.0 — Mobile API Completeness & GraphQL Full Coverage ✅ COMPLETED

**Released**: February 16, 2026
**Theme**: Mobile Integration Readiness, GraphQL 33-Domain Coverage, CI/CD Hardening

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| Mobile API Endpoints | ✅ | 21 missing endpoints across Privacy (11), Commerce (4), Card Issuance (3), Mobile (2), Wallet (1) |
| GraphQL Full Coverage | ✅ | 9 remaining domain schemas added, completing 33-domain coverage |
| GraphQL Integration Tests | ✅ | 14-domain integration test suite |
| Blockchain Models | ✅ | BlockchainAddress/Transaction Eloquent models with UUID, migration, controller |
| Test Quality | ✅ | 42 new feature tests, 9 pre-existing failures fixed, behavioral test conversions |
| CI Hardening | ✅ | k6 non-blocking, per-scenario thresholds, PHPStan bootstrap, PHPCS fixes |
| Security | ✅ | axios CVE fix, PHPStan generic types, MariaDB timestamp fixes |

---

## v5.1.1 — Mobile App Landing Page ✅ COMPLETED

**Released**: February 16, 2026
**Theme**: Mobile App Teaser, CI Test Stability

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| Mobile App Landing Page | ✅ | Futuristic dark-theme page at `/app` with email signup, feature cards, Shamir's SSS explainer, platform architecture section, FAQ |
| Azure HSM Test Fix | ✅ | Resolved flaky OAuth token caching test — race condition with parallel Redis in CI |

---

## v5.1.4 — Refresh Token Mechanism ✅ COMPLETED

**Released**: February 18, 2026
**Theme**: Proper Access/Refresh Token Pairs, Tech Debt, Documentation

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| Refresh token mechanism | ✅ | Access tokens (short-lived, role-based) paired with refresh tokens (`['refresh']` ability, 30-day default) via Sanctum `abilities` column — no DB migration |
| Token rotation | ✅ | `POST /api/auth/refresh` revokes old access+refresh pair, issues new pair; prevents replay attacks |
| Public refresh endpoint | ✅ | `/refresh` route moved out of `auth:sanctum` middleware — works after access tokens expire; accepts token via body or `Authorization: Bearer` |
| Auth response enrichment | ✅ | `refresh_token` and `refresh_expires_in` in login, register, passkey auth, and refresh responses |
| Session limit fix | ✅ | `enforceSessionLimits()` now excludes refresh tokens from concurrent session count |
| PHPStan config fix | ✅ | `config/sanctum.php` `explode()` type error resolved with `(string)` cast |
| OpenAPI docs update | ✅ | Swagger annotations for login and register endpoints now include `refresh_token` and `refresh_expires_in` |
| Security tests | ✅ | 5 new tests: refresh after expiry, reject access tokens for refresh, reject expired refresh tokens, token rotation, missing token |

---

## v5.1.3 — Mobile API Compatibility ✅ COMPLETED

**Released**: February 17, 2026
**Theme**: Mobile Onboarding Fixes, Auth Response Standardization, Token Refresh

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| Optional `owner_address` | ✅ | `POST /api/v1/relayer/account` no longer requires `owner_address` — derives deterministic address from authenticated user during onboarding |
| Auth response standardization | ✅ | Register endpoint now returns standard `{ success, data }` envelope with full User model, matching login format |
| Token refresh endpoint | ✅ | `POST /api/auth/refresh` implemented — revokes current token, issues new one with fresh expiration |
| Logout-all endpoint | ✅ | `POST /api/auth/logout-all` implemented — revokes all tokens across all devices |
| Passkey auth response | ✅ | `authenticate` now returns `user` object and `expires_in` for consistent mobile session handling |
| Rate limiter crash fix | ✅ | `TransactionRateLimitMiddleware.incrementCounters()` no longer crashes on unknown transaction types (`relayer`) |

---

## v5.1.2 — Production Landing Page Fix ✅ COMPLETED

**Released**: February 16, 2026
**Theme**: Production CSS Fix, CSP Compliance

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| Standalone Tailwind CSS | ✅ | Pre-compiled `public/css/app-landing.css` via Tailwind CLI — no Vite dependency |
| CSP Compliance | ✅ | Self-hosted CSS instead of CDN script — no CSP `script-src` changes needed |

### Root Cause
The `/app` landing page rendered correctly locally but broke in production because `public/build/` is gitignored. The Vite-compiled CSS on production was built before `app.blade.php` existed, so Tailwind purged all its utility classes. Initial CDN fix was blocked by Content Security Policy. Final solution: pre-compiled standalone CSS committed to git.

## v5.5.0 — Production Relayer & Card Webhooks ✅ COMPLETED

**Released**: February 21, 2026

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| ERC-4337 Pimlico v2 | ✅ | Production bundler, paymaster, smart account factory integration |
| Marqeta Webhook Auth | ✅ | Basic Auth + HMAC signature verification for card webhooks |
| .env.zelta.example | ✅ | Full production environment template synced |
| Platform Hardening | ✅ | IdempotencyMiddleware, E2E banking tests, multi-tenancy isolation |

---

## v5.6.0 — RAILGUN Privacy Protocol ✅ COMPLETED

**Released**: February 28, 2026

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| RailgunBridgeClient | ✅ | HTTP client for Node.js RAILGUN bridge service |
| RailgunMerkleTreeService | ✅ | Implements MerkleTreeServiceInterface via bridge |
| RailgunZkProverService | ✅ | Implements ZkProverInterface via bridge |
| RailgunPrivacyService | ✅ | Orchestrator for shield/unshield/transfer flows |
| RailgunWallet Model | ✅ | Encrypted wallet data per user with UUID keys |
| ShieldedBalance Model | ✅ | Cached shielded token balances per network |
| 4-Chain Support | ✅ | Ethereum, Polygon, Arbitrum, BSC (Base not supported by RAILGUN) |
| 57 Tests | ✅ | Unit and feature tests with Http::fake() bridge mocking |

---

## v5.7.0 — Mobile Rewards & Security Hardening ✅ COMPLETED

**Released**: February 28, 2026

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| Rewards Domain | ✅ | Complete gamification: quests, XP/levels, points shop, daily streaks |
| Race-Safe Operations | ✅ | DB::transaction() + lockForUpdate() for quest completion and redemption |
| WebAuthn Hardening | ✅ | rpIdHash, UP/UV flags, COSE alg/curve validation, origin check |
| Recent Recipients | ✅ | Deduplicated send history endpoint with limit parameter |
| Notification Unread Count | ✅ | Badge count endpoint for mobile home screen |
| Route Aliases | ✅ | Mobile-friendly v1 paths for create-account, estimate-fee, data-export |
| Error Code Specificity | ✅ | QUEST_NOT_FOUND, QUEST_ALREADY_COMPLETED, ITEM_OUT_OF_STOCK, etc. |
| 44 Feature Tests | ✅ | Full coverage including edge cases and race conditions |

### Breaking Changes (Mobile)
- Registration challenge: `POST /api/auth/passkey/challenge` with `{type: 'registration'}` → `POST /api/v1/auth/passkey/register-challenge`
- GET challenge route removed (security — challenges are POST-only)
- Estimate fee alias changed from GET to POST

---

---

## v5.8.0 — Mobile Go-Live ✅ COMPLETED

**Released**: March 1, 2026

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| Rewards GraphQL | ✅ | 35th GraphQL domain schema |
| Rewards Admin | ✅ | Filament admin resources for quests, XP, shop, streaks |
| OpenAPI Attributes | ✅ | Documentation schemas + RewardsController migrated to PHP 8 attributes |
| Mobile v5.7.1 hotfix | ✅ | Handover items #2, #4, #7 resolved |
| Pimlico Bundler | ✅ | Real ERC-4337 submission, receipt query, config-driven tokens |
| Marqeta Cards | ✅ | Card listing + transactions via Marqeta adapter |
| DB Merchants | ✅ | Commerce merchants backed by database with search/pagination |
| Chainalysis Sanctions | ✅ | Sanctions screening endpoint via Chainalysis adapter |
| Recovery Shard Backup | ✅ | Cloud backup CRUD endpoints for Shamir key recovery |
| WebSocket Channels | ✅ | 4 mobile-aligned channels (privacy, commerce, trustcert, user) |
| Privacy Calldata | ✅ | Encrypted calldata persistence, dual-lookup retrieval, tx-hash update |

### Key Details
- PRs #670-#677 (7 feature PRs + 1 release doc PR)
- All 13 mobile go-live items resolved (11 code + SSL deferred + env ops)
- `privacy_transactions` table with AES-256 encrypted calldata
- `PrivacyTransaction` model with UUID PK, user scopes, dual-lookup (tx_hash/UUID)
- 21+ new tests for privacy calldata

---

## v5.9.0 — OpenAPI Migration & Security Hardening ✅ COMPLETED

**Released**: March 1, 2026

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| Token Expiration Enforcement | ✅ | Global `CheckTokenExpiration` middleware in api group |
| Scope-Based Authorization | ✅ | `EnforceMethodScope` middleware: GET→read, POST/PUT/PATCH→write, DELETE→delete |
| OpenBanking Cleanup | ✅ | 501 stubs replaced with 503 Service Unavailable |
| OpenAPI PHP 8 Migration | ✅ | 173 files migrated from `@OA\` docblocks to `#[OA\]` attributes |
| Doctrine Annotations Removed | ✅ | `doctrine/annotations` dependency removed from composer.json |
| WebAuthn COSE Hardening | ✅ | Fixed null bypass in algorithm/curve validation, removed unsupported RS256 |
| SSL Pinning Endpoint | ✅ | `GET /api/v1/mobile/ssl-pins` for certificate pinning |
| GDPR Async Export | ✅ | 202 Accepted + `ProcessGdprDataExport` job + status polling |
| Notification WebSocket | ✅ | `NotificationCountUpdated` broadcast on `user.{userId}` channel |

### Key Details
- PRs #679-#683 (5 PRs: 3 security + 1 migration + 1 mobile feedback)
- Phase 1: Security Hardening — global token expiration, method-based scope enforcement, OpenBanking stub cleanup
- Phase 2: OpenAPI Migration — custom `bin/migrate-openapi-v2.php` script, batch conversion, `doctrine/annotations` removed
- Phase 3: Mobile Feedback — WebAuthn COSE fixes, SSL pinning, GDPR async, notification real-time count
- Mobile developer feedback triaged: 4 items fixed, 4 already resolved in v5.8.0, 4 not actionable

---

## Version 5.10.0 - Performance Wiring & API Maturity ✅ RELEASED

**Release Date**: March 2, 2026
**Theme**: Performance Wiring & API Maturity

### Summary

Wire existing observability infrastructure to production routes and improve API maturity with standardized error responses and RFC 8594 deprecation headers.

### Delivered Features

| Feature | Status | Details |
|---------|--------|---------|
| Observability Middleware Wiring | ✅ | 5 middleware applied to API group: StructuredLogging, Metrics, QueryPerformance, CachePerformance, Tracing |
| Middleware Aliases | ✅ | Register `metrics`, `cache.performance`, `tracing` aliases |
| Standardized Error Responses | ✅ | All API errors include `error` code + `request_id` fields |
| Error Code Mapping | ✅ | `VALIDATION_ERROR`, `UNAUTHENTICATED`, `FORBIDDEN`, `NOT_FOUND`, `RATE_LIMITED`, `SERVER_ERROR` |
| RFC 8594 Deprecation Headers | ✅ | `Deprecation`, `Sunset`, `Link` headers on legacy endpoints |
| Legacy Route Tagging | ✅ | `/api/profile` and `/api/kyc/documents` sunset 2026-09-01 |
| Integration Tests | ✅ | 11 middleware integration tests + 5 error response tests + 8 deprecation tests |

### Key Details
- PRs #691-#694 (4 PRs)
- Phase 1: Wire 5 existing observability middleware to API route group
- Phase 2: Add comprehensive integration tests for middleware stack
- Phase 3: Standardize API error responses with semantic error codes and request_id
- Phase 4: RFC 8594 deprecation headers for legacy API endpoints

---

## v5.11.0 — Mobile API Maturity & Website Launch ✅ COMPLETED

**Released**: March 5, 2026

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| GDPR Export Download | ✅ | Secure download endpoint + recovery shard blob storage |
| Mobile API Fixes | ✅ | 7 items from handoff audit resolved |
| Website Production Launch | ✅ | `SHOW_PROMO_PAGES` env flag for production visibility |
| Homepage Content Refresh | ✅ | Updated for v5.11.0 |
| App Landing Refresh | ✅ | Developer hub, feature pages content refresh |

---

## v5.12.0 — Design System v2, Onramper, CI Pipeline Green ✅ COMPLETED

**Released**: March 10, 2026

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| Notifications API | ✅ | Paginated list with type filtering |
| Banners API | ✅ | Admin panel for promotional carousel |
| Gas Sponsorship | ✅ | Free user transaction gas sponsorship service |
| Referral System | ✅ | Code generation, sponsorship rewards, KYC-triggered |
| On/Off Ramp API | ✅ | Provider-agnostic Onramper integration with session management |
| Foodo Insights | ✅ | Restaurant analytics dashboard |
| Frontend Design Overhaul | ✅ | Comprehensive design system v2, feature hero dark design |
| Investor Feedback Polish | ✅ | 3 refactor PRs: mobile UX, security, configurable copy |

---

## v5.13.0 — Zelta Rebrand & Landing Page ✅ COMPLETED

**Released**: March 15, 2026

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| Zelta Landing Page | ✅ | Neo-brutalist design: mint/lavender gradients, Space Grotesk fonts, 3px borders |
| Landing Page Refactor | ✅ | DRY brutalist utilities, ARIA accessibility, vanilla JS |
| CSP Fix | ✅ | Compiled Tailwind CSS (14KB) replacing CDN, GA CSP fix |
| SEO Metadata | ✅ | "Agentic Payments" title/description/keywords, JSON-LD schemas |
| OG Images | ✅ | New 1200x630 and 1024x512 images with card visuals |
| Email Branding | ✅ | 7 mail classes: `config('brand.name')` instead of hardcoded |
| Favicon Rebrand | ✅ | 14 icon files: Z in mint neo-brutalist style |
| Brand Config | ✅ | Defaults updated to Zelta, `@zelta.app` emails |
| SchemaHelper | ✅ | Dynamic `config('brand.name')` in all schemas |
| Footer/API/Docs | ✅ | Dynamic brand in footer copyright, OpenAPI, PublicAPI |

---

## v5.14.0 — RPC Optimization & WebSocket Balance Events ✅ COMPLETED

**Released**: March 15, 2026
**Theme**: Eliminate polling, reduce Alchemy RPC costs by 90%+

### Problem
Mobile app polling `wallet/balances` + `wallet/state` every 60s generated ~98K Alchemy RPC calls/day from a single device. `eth_blockNumber` and `eth_gasPrice` had zero caching. `MobileWalletController` type-hinted the concrete `WalletBalanceService` instead of the interface, bypassing the demo/production service swap entirely.

### Delivered

| Feature | Status | Description |
|---------|--------|-------------|
| RPC Call Caching | ✅ | Cache `getBlockNumber`, `getGasPrice`, `getMaxPriorityFeePerGas` with 15s TTL |
| Balance Cache TTL | ✅ | Increased from 30s → 120s (configurable via `BALANCE_CACHE_TTL`) |
| Interface Fix | ✅ | `MobileWalletController` now uses `WalletBalanceProviderInterface` — demo/prod swap works |
| `wallet.balance_updated` Event | ✅ | Broadcast on `private-wallet.{userId}` when token transfer detected |
| `wallet.state_changed` Event | ✅ | Broadcast when smart account created/deployed |
| `privacy.balance_updated` Event | ✅ | Broadcast when shield/unshield/transfer completes |
| Alchemy Webhook Controller | ✅ | `POST /api/webhooks/alchemy/address-activity` with HMAC-SHA256 verification |
| Channel Authorization | ✅ | `private-wallet.{userId}` registered in channels.php |

### Key Details
- PRs #752-#753
- Expected impact: ~90% reduction in Alchemy RPC calls (98K → ~10K/day)
- Mobile PR #260 (client side) fully compatible
- New env vars: `RPC_CACHE_TTL`, `BALANCE_CACHE_TTL`, `ALCHEMY_WEBHOOK_SIGNING_KEY`

---

## v6.0.0 — Platform Completeness & Developer Ecosystem ✅ RELEASED

**Released**: March 17, 2026
**Theme**: Complete all domains, launch plugin ecosystem, extend developer portal

### Domain Completion Audit (March 15, 2026)

**43 domains total — 38 feature-complete, 5 need attention:**

| Domain | Current | Target | Gap |
|--------|---------|--------|-----|
| Activity | ~30% | 80% | Expand beyond basic audit log — add event timeline, user activity feeds |
| Contact | ~30% | 70% | Add auto-responders, ticket assignment, status tracking |
| Newsletter | ~40% | 80% | Add campaign management, segmentation, templates, analytics |
| Performance | ~50% | 80% | Real optimization services, query analysis, caching recommendations |
| Webhook | ~70% | 95% | Add HMAC signature verification, event filtering, retry policies |

### Phase 1 — Developer Portal Extension

| Task | Priority | Description |
|------|----------|-------------|
| Plugin Development Guide | HIGH | Tutorial for building plugins: hooks API, permissions, sandbox, manifest format, security scan rules |
| GraphQL Documentation | HIGH | Developer-facing docs for 35 GraphQL schemas with query examples |
| Agent/MCP Development Guide | MEDIUM | How to build MCP tools, register agents, use AI orchestration |
| Event Streaming Docs | MEDIUM | Redis Streams publisher/consumer usage, event subscription patterns |
| Plugin SDK Package | LOW | Composer package with base classes, interfaces, and testing helpers |

### Phase 2 — Plugin Marketplace UI

| Task | Priority | Description |
|------|----------|-------------|
| Public Marketplace Page | HIGH | Customer-facing browse, search, filter, install plugins |
| Plugin Detail Page | HIGH | Description, screenshots, reviews, ratings, install button |
| Plugin Review System | MEDIUM | User reviews and ratings (PluginReview model exists) |
| Example Plugins | MEDIUM | 3-5 sample plugins demonstrating hooks, permissions, sandbox |
| Plugin Versioning UI | LOW | Update notifications, changelog, rollback |

### Phase 3 — Domain Completeness

| Task | Priority | Description |
|------|----------|-------------|
| Webhook HMAC Signing | HIGH | Signature verification for webhook deliveries (security gap) |
| Newsletter Campaigns | MEDIUM | Campaign builder, segmentation, scheduling, analytics |
| Activity Timeline | MEDIUM | User activity feeds, event-driven activity tracking |
| Performance Optimization | LOW | Real query analysis, N+1 detection, caching recommendations |
| Contact Ticketing | LOW | Auto-responders, assignment, status tracking |

### Phase 4 — Sub-Product Detail Pages

| Task | Priority | Description |
|------|----------|-------------|
| Exchange Detail Page | MEDIUM | Individual product page with features, pricing, API docs |
| Lending Detail Page | MEDIUM | Loan products, rates, application flow |
| Stablecoins Detail Page | MEDIUM | Supported stablecoins, reserve transparency, minting |
| Treasury Detail Page | MEDIUM | Portfolio tools, rebalancing strategies, reporting |

### Success Criteria — ALL COMPLETE (19/19)

- [x] Plugin development guide published in developer portal (PR #755)
- [x] GraphQL documentation page live (PR #756)
- [x] Event Streaming & MCP/Agent docs live (PR #757)
- [x] Plugin SDK documentation with complete reference (PR #775)
- [x] Public plugin marketplace UI functional (PR #770)
- [x] Plugin detail page with reviews, versioning, install commands (PR #770, #775)
- [x] Plugin review system — security reviews displayed on detail page (PR #775)
- [x] 2 example plugins: payment-analytics, compliance-notifier (PR #775)
- [x] Plugin versioning UI — version info + last updated on detail page (PR #775)
- [x] Webhook HMAC signing + encrypted secrets at rest (PR #760)
- [x] Newsletter campaigns — Campaign model + CampaignService with full lifecycle (PR #773, #774)
- [x] Activity timeline — ActivityService with logging, user feeds, stats, purge (PR #773)
- [x] Performance optimization — PerformanceReportService with KPIs, alerts, history (PR #773, #774)
- [x] Contact ticketing — ContactTicketService with workflow, auto-responder, stats (PR #773, #774)
- [x] Sub-product detail pages — Exchange, Lending, Stablecoins, Treasury (existed, rebranded PR #772)
- [x] All developer portal content rebranded to Zelta (PRs #748-#750, #759, #772)
- [x] Complete brand cleanup — 71 blade templates, 353 replacements (PR #772)
- [x] Security review + hardening pass (PRs #759, #760, #770, #774)
- [x] Token contract Alchemy webhook — scalable to unlimited users (PR #758)

### Delivered (March 17, 2026)

**Phase 1 — Developer Portal (5/5 COMPLETE):**
- Plugin Development Guide: 17 hooks, 12 permissions, lifecycle, manifest reference (PR #755)
- GraphQL API Docs: 35 domain schemas, subscriptions, rate limits (PR #756)
- Event Streaming Docs: 15 Redis Streams, publisher/consumer API (PR #757)
- MCP/AI Agent Docs: 16 banking tools, custom tool tutorial (PR #757)
- Plugin SDK: plugins/README.md with complete reference, interfaces, CLI commands (PR #775)

**Phase 2 — Plugin Marketplace UI (5/5 COMPLETE):**
- Public browse/search page with pagination, vendor + status filters (PR #770)
- Plugin detail page with permissions, dependencies, install commands (PR #770)
- Security reviews displayed on detail page with score/status (PR #775)
- 2 example plugins: payment-analytics (hooks), compliance-notifier (external API) (PR #775)
- Version info + last updated on detail page (PR #775)
- Security hardened: LIKE injection, route constraints, URL validation, production fallbacks (PR #770)

**Phase 3 — Domain Completeness (5/5 COMPLETE):**
- Webhook: encrypted secrets, HMAC signing, branded User-Agent (PR #760)
- Newsletter: Campaign model with draft/scheduled/sent lifecycle, CampaignService with lockForUpdate, cursor-based sending (PR #773, #774)
- Activity: ActivityService with logging, user timelines, system feed, stats, purge (PR #773)
- Contact: ContactTicketService with assign/respond/close workflow, status guards, auto-responder (PR #773, #774)
- Performance: PerformanceReportService with DB-level KPIs, threshold alerts, cached dashboard (PR #773, #774)

**Phase 4 — Sub-Product Detail Pages (4/4 COMPLETE):**
- Exchange, Lending, Stablecoins, Treasury detail pages (existed, rebranded in PR #772)

### Also Delivered (Not in Original Roadmap)
- RPC caching — 90% reduction in Alchemy calls (PR #752)
- WebSocket balance events — replaces 60s mobile polling (PR #753)
- Token contract Alchemy webhook — 6 contracts, scales to unlimited users (PR #758)
- Flaky CI test fix — UserOperationSigningServiceTest parallel isolation (PR #773)
- Complete Zelta rebrand — 71 blade templates, 353 replacements (PR #772)

### PRs: #746-#777 (23 PRs)

---

## v6.1.0 — Feature Completeness & Operational Hardening (COMPLETED)

**Completed**: March 27, 2026 (delivered across v6.2.0–v6.12.0)
**Theme**: Every advertised feature at 100% — no gaps between marketing and implementation

### Comprehensive Feature Audit (March 17, 2026)

Professional architect audit of ALL 43 domains against what the features pages advertise.
15 domains at 75%+, 7 domains at 50-70%, 1 feature advertised but not implemented.

### Phase 1 — Security: Post-Quantum Cryptography (CRITICAL)

Features page advertises "quantum-resistant encryption" under Bank-Grade Security,
but zero quantum-related code exists. This is a credibility gap that must be fixed first.

> **Outcome (reviewed for v7.19.2).** The plan below was not delivered as written. The shipped services in `app/Domain/Security/Services/PostQuantum/` are an experimental hybrid built on X25519 and Ed25519 with a hash-based layer. They are named ML-KEM-768 and ML-DSA-65, but they are not a standard ML-KEM or ML-DSA implementation and do not provide post-quantum security.

| Task | Priority | Description |
|------|----------|-------------|
| Post-Quantum Key Encapsulation | CRITICAL | Implement ML-KEM (Kyber) for key exchange using phpseclib/libsodium |
| Post-Quantum Digital Signatures | CRITICAL | Implement ML-DSA (Dilithium) for digital signatures |
| Hybrid Encryption Service | CRITICAL | Classical + post-quantum hybrid mode for backwards compatibility |
| Quantum-Safe Key Rotation | HIGH | Key rotation service that upgrades existing keys to PQ-safe |
| Update Security Feature Page | HIGH | Accurate documentation of what PQ algorithms are implemented |

### Phase 2 — Card Issuance: card-issuing integration adapter (e.g. Rain API) (HIGH)

Card Issuance domain is thin (55%) — no persistent models, only demo adapter.

| Task | Priority | Description |
|------|----------|-------------|
| Rain Card Issuer Adapter | HIGH | Implement CardIssuerInterface for Rain API (create, freeze, fund, spend limits) |
| Card Model + Migration | HIGH | Persistent Card model with status, last4, network, funding source |
| Cardholder Model | HIGH | KYC-linked cardholder with shipping address, verification status |
| Transaction Sync | MEDIUM | Sync card transactions from Rain webhooks |
| Card Management API | MEDIUM | REST + GraphQL endpoints for card lifecycle |

### Phase 3 — Banking Integration Completion (60% → 90%)

| Task | Priority | Description |
|------|----------|-------------|
| Complete syncBankAccounts | HIGH | Real implementation instead of empty collection stub |
| Open Banking Adapter | HIGH | PSD2/Open Banking API connector for EU bank data |
| Bank Transfer Service | MEDIUM | Complete inter-bank transfer workflow with status tracking |
| Account Verification | MEDIUM | Micro-deposit or instant verification flow |

### Phase 4 — Multi-Tenancy Hardening (50% → 90%)

| Task | Priority | Description |
|------|----------|-------------|
| Tenant Provisioning Service | HIGH | Create/configure/migrate tenants programmatically |
| Tenant Middleware | HIGH | Auto-resolve tenant from subdomain/header/token |
| Tenant Data Isolation Tests | MEDIUM | Verify no cross-tenant data leakage |
| Tenant Billing/Usage | LOW | Usage metering per tenant |

### Phase 5 — Event Streaming Hardening (50% → 85%)

| Task | Priority | Description |
|------|----------|-------------|
| Dead Letter Queue | HIGH | Failed messages routed to DLQ for manual review |
| Backpressure Handling | MEDIUM | Slow consumer detection + pause/resume |
| Stream Health Dashboard | MEDIUM | Lag metrics, consumer health, throughput charts |
| Message Schema Registry | LOW | Schema validation for published events |

### Phase 6 — Cross-Chain & DeFi Production Adapters (65-70% → 85%)

| Task | Priority | Description |
|------|----------|-------------|
| Wormhole Production Adapter | MEDIUM | Real Wormhole SDK integration (VAA submission) |
| Circle CCTP Adapter | MEDIUM | Real CCTP integration for USDC bridging |
| Uniswap V3 Quoter | MEDIUM | Real on-chain quote via Quoter contract |
| Aave V3 Position Reader | LOW | Read user positions from Aave on-chain |

### Phase 7 — Privacy ZK Production Prover (70% → 85%)

| Task | Priority | Description |
|------|----------|-------------|
| SnarkJS Integration | MEDIUM | Production ZK prover using SnarkJS/Circom |
| Trusted Setup Ceremony | LOW | SRS manifest for production circuit params |
| Proof Verification On-Chain | LOW | Solidity verifier contract integration |

### Success Criteria

- [x] Hybrid encryption service shipped. The post-quantum layer is a hash-based placeholder, not ML-KEM or ML-DSA (see the `PostQuantum/` docblocks)
- [x] Rain card issuing adapter with persistent models
- [x] Banking syncBankAccounts fully implemented
- [x] Tenant provisioning service with middleware
- [x] Dead letter queue for event streaming
- [x] Every feature page claim backed by real code
- [x] All domains at 80%+ completeness

### v6.1.1 — Deferred Items (COMPLETED)

| Task | Status | Description |
|------|--------|-------------|
| Card Transaction Sync | DONE | CardTransactionSyncService with webhook processing (created/settled/declined/reversed) + polling |
| Card Management API | DONE | REST: CardholderController (list/create/show), GraphQL: full card lifecycle mutations + cardholder queries |
| Bank Transfer Service | DONE | BankTransferService with state machine (initiated→pending→processing→completed/failed), status tracking, cancellation |

---

### v6.2.0 — Visa CLI Integration (COMPLETED)

**Release Date**: March 21, 2026
**Theme**: Programmatic card payments for AI agents via the third-party Visa CLI tool (integration adapter; no partnership or endorsement implied)

| Component | Files | Description |
|-----------|-------|-------------|
| Domain Foundation | 32 | Contracts, services, models, migrations, events, exceptions, enums, data objects |
| MCP Tools | 2 | `visacli.payment` + `visacli.cards` for AI agent workflows |
| Payment Gateway | 2 | Invoice collection endpoint + webhook handler with HMAC verification |
| Card Enrollment | 1 | Event-driven sync to CardIssuance domain |
| Artisan Commands | 3 | `visa:status`, `visa:enroll`, `visa:pay` |
| Test Suite | 9 | 52 tests (unit, feature, integration) — all passing |
| Documentation | 3 | Feature page, feature index card, markdown docs |

**Security hardening**: SSRF prevention, atomic spending limits with row-level locking, webhook replay protection, log redaction, production-enforced signature verification.

---

### v6.3.0 — Virtuals Protocol Agent Integration (COMPLETED)

**Release Date**: March 23, 2026
**Theme**: AI Agent Commerce — Spending-limit bridge for autonomous agents

| Component | Files | Description |
|-----------|-------|-------------|
| VirtualsAgent Domain | 15 | Model, 6 services, 3 DTOs, 3 events, enum, config, migration |
| REST API | 2 | 7 endpoints for mobile agent management + aGDP reporting |
| ACP Bridge | 1 | Maps Virtuals ACP job requests to 5 Zelta service categories |
| Token Tracking | 1 | ERC-20 agent token balance reads via EthRpcClient |
| aGDP Reporting | 1 | Aggregate economic output metrics per agent/period |
| Pimlico Enforcement | 1 | Session key policy bridge for on-chain spending limits |
| TrustCert Extension | 1 modified | Agent-scoped certificate lookup (`?agent_id=` parameter) |
| Filament Dashboard | 5 | Full CRUD with suspend/activate actions, status badges |
| Feature Page | 1 | `/features/virtuals-protocol` with ACP catalog + code examples |
| Documentation | 1 | Architecture spec with 8-phase roadmap |

**Security hardening**: Atomic onboarding (DB transactions + lockForUpdate), input validation (agent ID pattern, employer existence, chain whitelist, spending limit caps), TrustCert delimiter injection prevention, URL format validation in ACP bridge, approved UserOp audit logging.

**Integration points**: ACP Service Provider (5 services), Butler discovery (via ACP), Agent Token tracking, aGDP reporting endpoint.

---

### v6.3.1 — Admin CLI & Registration Control (COMPLETED)

**Release Date**: March 23, 2026
**Theme**: Production Access Control

| Feature | Description |
|---------|-------------|
| `user:create --admin` | Create users via CLI (interactive or scripted) |
| `user:promote` / `user:demote` | Manage admin roles with audit logging |
| `user:admins` | List all admin users |
| Registration control | `REGISTRATION_ENABLED=false` disables public registration in production |
| Defense-in-depth | CreateNewUser action also checks flag (abort 403 if bypassed) |
| Last-admin protection | Cannot demote the last admin user |
| Audit logging | All role changes logged with user ID and email |
| Horizon memory | Master supervisor limit increased to 128MB (configurable) |

---

### v6.3.2 — Production Hardening & Landing Page (COMPLETED)

**Release Date**: March 23, 2026
**Theme**: Admin Operations, TrustCert Mobile Fixes, Landing Page Expansion

| Feature | Description |
|---------|-------------|
| User invitation system | Email invites via CLI + Filament admin dashboard, 72h expiry, single-use tokens |
| Admin module visibility | `ADMIN_MODULES` env var hides irrelevant Filament groups (25 → 11 for Zelta) |
| TrustCert API fixes | Documents pre-populated, requirements include documents array, null responses for no cert |
| TrustCert status normalization | Stored as mobile-native: pending/in_review (was draft/submitted) |
| Landing page expansion | 6 feature tabs (+AI Agents, +Identity), 4 sub-cards, stats strip, expanded marquee |
| CTA button fix | Replaced nonexistent btn-outline-light with btn-outline across all feature pages |
| Invitation security | Rate limiting, DB transactions, role whitelist, Filament authorization, token not in CLI output |
| Sitemap production fix | Respects SHOW_PROMO_PAGES, auth pages removed, generated files untracked from git |

---

### v6.3.3 — Mobile API Fixes + CI Green (COMPLETED)

**Release Date**: March 23, 2026
**Theme**: TrustCert Mobile Compatibility, Avatar Upload, Referral Registration

| Feature | Description |
|---------|-------------|
| TrustCert test fixes | Updated all test assertions for new response format (pending/in_review, numeric levels, documents array, null for no cert) |
| Referral in registration | `POST /auth/register` accepts optional `referral_code`, tracks `referred_by`, self-referral prevention, audit logging |
| Avatar upload | `POST /api/v1/users/avatar` (multipart, 2MB, 4096px max), `DELETE /api/v1/users/avatar` |
| Avatar security | Image dimension validation (decompression bomb), 10/min upload rate limit |
| Document upload fix | Validation accepts `id_front,id_back,selfie,proof_of_address,source_of_funds` (was `identity,address,kyc,audit`) |
| Auth rate limit fix | `GET /auth/user` moved to 100/min query rate (was 5/min auth rate with 5-min lockout) |
| CI green | All 16 CI jobs passing: code quality, unit tests, feature tests, integration, security, performance, load |

---

### v6.4.0 — Machine Payments Protocol + AP2 Mandates + Solana (COMPLETED)

**Release Date**: March 23, 2026
**Theme**: Multi-Protocol Agent Payments, Google AP2, Solana Launch

| Component | Files | Description |
|-----------|-------|-------------|
| MachinePay Domain | 41 | Full MPP protocol: Stripe SPT, Tempo, Lightning, Card rails |
| MPP Middleware | 1 | `MppPaymentGateMiddleware` with `WWW-Authenticate: Payment` headers |
| MPP MCP Tools | 2 | `mpp.payment` + `mpp.discovery` with -32042 error code binding |
| MPP API | 3 | Protocol status, monetized resource CRUD, payment history |
| AP2 Mandates | 25 | Cart/Intent/Payment mandates, VDCs, MandateService lifecycle |
| AP2 MCP Tools | 2 | `agent_protocol.mandate` + `agent_protocol.vdc` |
| Multi-Protocol Bridge | 1 | X402 + MPP + AP2 protocol selection service |
| Solana x402 | 2 | `solana:mainnet` + `solana:devnet` in X402Network enum |
| Helius Webhook | 1 | Solana balance monitoring via Enhanced Transactions |
| Feature Page | 1 | `/features/machine-payments` with rail comparison |
| Legal Disclaimers | 3 | Rizon-style platform positioning (landing + footer + FAQ) |
| Documentation | 4 | MPP, AP2, Multi-Protocol, Mobile Handover docs |
| Tests | 6 | 32 tests, 115 assertions — all passing |
| Dependabot | 7 | Merged: symfony/http-client, waterline, postcss, 4 Docker actions |

**Security hardening**: Transaction-level locking on settlement idempotency, HMAC key separation (derived keys, never reuse app key), mandate state machine with `lockForUpdate`, admin-only resource monetization, blocked sensitive path prefixes, production environment guards on demo adapters.

**Protocol comparison**:
- **x402** (Coinbase): USDC on EVM + Solana, custom headers, facilitator settlement
- **MPP** (Stripe + Tempo): Multi-rail fiat+crypto, standard HTTP auth, HMAC challenges
- **AP2** (Google): Cart/Intent/Payment mandates with VDCs, wraps x402+MPP as payment methods

---

## Version 6.4.1 — Helius Auto-Sync + Security Hardening (RELEASED)

**Release Date**: March 23, 2026

- Helius webhook auto-sync for Solana address monitoring
- HMAC key separation (derived domain-specific keys)
- Settlement idempotency with `lockForUpdate`
- CI fix: K8s workflow manual trigger only

---

## Version 6.4.2 — HyperSwitch Payment Orchestration (RELEASED)

**Release Date**: March 23, 2026

- HyperSwitch integration: 150+ payment connectors, smart routing, failover
- REST client for payments, refunds, customers, connectors
- HMAC-SHA512 webhook verification

---

## Version 6.4.3 — Swagger 403 Fix (RELEASED)

**Release Date**: March 23, 2026

- Moved `public/docs/` to `public/postman/` to resolve nginx 403 on Swagger
- HyperSwitch PHPStan compliance

---

## Version 6.5.0 — SMS Multi-Rail Payments + Mobile Launch (RELEASED)

**Release Date**: March 24, 2026
**Theme**: First Third-Party SMS Integration + Mobile Readiness

### SMS Domain (VertexSMS)

| Component | Files | Description |
|-----------|-------|-------------|
| SMS Service | 6 | VertexSMS client, pricing, settlement, exchange rates |
| SMS Controller | 2 | Send (MPP-gated), rates, status, DLR webhook |
| x402 Rail Adapter | 1 | Bridges x402 facilitator as MPP payment rail |
| MCP Tool | 1 | `sms.send` for AI agent SMS discovery |
| AP2 Mandate | 1 | `SmsIntentMandate` template for enterprise campaigns |
| Migration | 1 | `sms_messages` table |
| Partner Spec | 1 | Multi-rail integration guide for VertexSMS |

### Mobile Launch Readiness

| Component | Description |
|-----------|-------------|
| Quest Triggers | 5 auto-completion listeners (login, payment, card, shield, transaction) |
| Device Attestation | Apple App Attest + Google Play Integrity verifiers |
| JIT Funding | Real balance via AccountQueryService (demo fallback) |
| Handover Doc | Complete mobile developer specification |

### Security Hardening
- DLR webhook: `DB::transaction` + `lockForUpdate` + forward-only state machine
- Rate limiting: SMS send (60/min), DLR webhook (200/min)
- E.164 phone validation, zero-rate pricing guard
- Stripe Connect with `transfer_data` for direct provider settlement

### PaymentRail Enum
- New `X402_USDC` case for USDC payments via x402 facilitator
- Total rails: Stripe SPT, Tempo, Lightning, Card, x402 USDC

---

## Version 6.6.0 — Zelta CLI, Payment SDK, Solana HSM, WebSocket Payments (RELEASED)

**Release Date**: March 26, 2026
**Theme**: Developer Tooling + Payment Protocol Expansion

- Zelta CLI v0.2.0 (25 commands across 8 resource groups)
- Zelta Payment SDK (packages/zelta-sdk — Packagist-ready)
- x402 .well-known/x402-configuration discovery endpoint
- Solana first-class rail (Ed25519 + HSM signer + verifier)
- Protocol subdomains (x402.api.* / mpp.api.*)
- WebSocket payment gate (paid channel subscriptions)
- CLI distribution pipeline (PHAR, npm, Homebrew, GH Releases)
- SMS demo seeding + mobile rewards auto-creation
- 4 security fixes from code review (payment verification guards, IDOR, key masking)
- PRs: #828–#849 (20 PRs merged)

---

## Version 6.7.0 — A2A Protocol + Developer Ecosystem (RELEASED)

**Release Date**: March 27, 2026
**Theme**: Agent-to-Agent Protocol Compliance + Developer Experience

### A2A Protocol Spec Compliance
- A2A Agent Card at /.well-known/agent.json (5 skills, streaming/push support)
- A2A Task lifecycle: send, get, cancel, list endpoints
- A2ATaskState enum with 6 states + validated transitions
- A2ATask model with UUID, state machine, query scopes

### Developer Ecosystem
- SDK Packagist publish workflow (triggered on sdk-v* tags)
- API Sandbox at /developers/sandbox (client-side API testing tool)
- 7 smoke tests for critical pages and API endpoints

### Cleanup
- Exchange LiquidityRetryPolicy TODO resolved
- VERSION_ROADMAP.md updated through v6.7.0

---

## Version 6.8.0 — Card Issuance Completion (RELEASED)

**Release Date**: March 27, 2026
**Theme**: Card Issuance Feature Completeness

### GraphQL API Completion
- 3 missing query resolvers: CardTransactionsQuery, CardholdersQuery, CardholderQuery
- 5 missing mutation resolvers: CreateCard, FreezeCard, UnfreezeCard, CancelCard, CreateCardholder
- All 12 GraphQL operations now fully functional (was 3/12)

### Spend Limit Enforcement
- SpendLimitEnforcementService with daily/monthly cache-backed tracking
- Integrated into JIT funding authorization flow
- DECLINED_LIMIT_EXCEEDED decision for over-limit transactions

### Testing
- 18 tests passing (12 GraphQL integration + 6 spend limit unit)
- PHPStan Level 8 compliant

---

## Version 6.9.0 — Banking Integration Hardening (RELEASED)

**Release Date**: March 27, 2026
**Theme**: Banking REST API + GraphQL Completion

### REST API Controllers
- BankingController: 8 endpoints (connect, disconnect, connections, accounts, sync, transfer, status, health)
- AccountVerificationController: 3 endpoints (micro-deposit initiate/confirm, instant verify)
- BankWebhookController: 2 endpoints (transfer-update, account-update) with HMAC signature verification

### GraphQL Completion
- Fixed AggregatedBalanceQuery (was returning hardcoded 0.0)
- Added BankTransfersQuery for transfer history
- Added CancelTransferMutation with state machine validation
- Registered banking.graphql in Lighthouse schema

### Testing
- 24 tests passing (14 REST controller + 10 GraphQL integration)
- PHPStan Level 8 compliant

---

## Version 6.10.0 — Multi-Tenancy Hardening (RELEASED)

**Release Date**: March 27, 2026
**Theme**: Tenant Security, Audit Logging, Plan Enforcement

### Audit Logging
- TenantAuditLog model + tenant_audit_logs migration
- TenantAuditService integrated into all TenantProvisioningService lifecycle methods
- Persistent audit trail for: create, suspend, reactivate, delete, plan change, config update

### Plan Enforcement
- EnforceTenantPlanLimits middleware — returns 429 when plan limits exceeded
- Integrates with TenantUsageMeteringService for real-time limit checking

### Soft-Delete & Lifecycle
- Tenant soft-delete with 14-day grace period (deletion_scheduled_at)
- restoreTenant() cancels scheduled deletion
- purgeTenant() enforces grace period before permanent deletion + DB drop

### Data Migration Hardening
- Table name whitelist in TenantDataMigrationService
- Rejects any non-whitelisted table names to prevent SQL injection vectors

---

## Version 6.11.0 — CrossChain/DeFi Production Adapters (RELEASED)

**Release Date**: March 27, 2026
**Theme**: Web3 Integration Layer + Production Protocol Adapters

### Infrastructure
- EthRpcClient — JSON-RPC client with circuit breaker, retry, multi-config URL resolution
- AbiEncoder — Solidity ABI encoding/decoding for address, uint256, uint16, uint32, bytes32, structs

### CrossChain Production Adapters
- Wormhole: TokenBridge.transferTokens() ABI encoding, Guardian VAA polling, destination receipt verification
- Circle CCTP: TokenMessenger.depositForBurn(), attestation polling, MessageTransmitter.receiveMessage()

### DeFi Production Adapters
- Uniswap V3: Quoter2.quoteExactInputSingle() struct encoding, SwapRouter02 with slippage protection
- Aave V3: Pool.supply/borrow/repay/withdraw() encoding, UiPoolDataProvider.getUserReservesData()

### Testing
- 52 new tests (AbiEncoder 25, EthRpcClient 13, Wormhole 6, Uniswap 8)

---

## Version 6.12.0 — Privacy ZK Production Prover (RELEASED)

**Release Date**: March 27, 2026
**Theme**: Zero-Knowledge Proving Infrastructure

### Circom Circuits (5)
- age_check.circom — age >= threshold without revealing birthdate
- residency_check.circom — region membership without revealing address
- kyc_tier_check.circom — KYC tier meets minimum without documents
- sanctions_check.circom — Merkle exclusion proof for sanctions clearance
- income_range_check.circom — income within range without exact amount

### Proving Infrastructure
- TrustedSetupService — Powers of Tau download, Groth16 setup, vkey/sol export
- CircuitCompilationService — Circom compilation wrapper, constraint counting
- ZkSetupCommand — `php artisan zk:setup --circuit=<name>` or `--all`
- SnarkjsProverService enhanced — .wasm validation, proving time metrics, constraint counts

### Solidity Verifiers (5)
- AgeCheckVerifier.sol, ResidencyCheckVerifier.sol, KycTierCheckVerifier.sol
- SanctionsCheckVerifier.sol, IncomeRangeCheckVerifier.sol

### Testing
- 33 new tests (TrustedSetup 13, CircuitCompilation 11, Roundtrip 9)
- PHPStan Level 8 compliant

---

## Version 7.0.0 — Major Release (RELEASED)

**Release Date**: March 28, 2026
**Theme**: Code Quality, SDK Stability, Deployment Readiness

### Web3 Infrastructure Consolidation
- Deprecated legacy Relayer EthRpcClient in favor of Infrastructure/Web3 canonical implementation
- Constructor injection for all 4 CrossChain/DeFi adapters (15 inline `new` sites eliminated)
- AbiEncoder and EthRpcClient now testable and mockable via DI

### Zelta SDK v1.0.0
- Version bump to 1.0.0 — stable API with typed DTOs and handler contracts
- PSR-4 autoload verified, PHPStan Level 8 clean

### Test Coverage Expansion
- 23 new tests: BankWebhookController (16 HMAC + payload tests), ZkSetupCommand (7 artisan tests)
- Total test suite stable across all domains

### Deployment Configuration Fixes
- Removed Marqeta sandbox URL from production env examples (was defaulting to sandbox API)
- Fixed `env()` calls in ProductionMerkleTreeService (would return null after config:cache)
- Helm Chart bumped to appVersion 7.0.0
- Added production guards to 5 demo services (Payment, Exchange, Lending, Stablecoin)

---

## Version 7.1.0 — Production Hardening (RELEASED)

**Release Date**: March 29, 2026
**Theme**: Observability, Mobile Compatibility, Security Readiness, Partner Onboarding

### Observability
- MetricsService with increment/gauge/timing + Prometheus exposition endpoint
- Health check endpoint (`/api/health`) with DB + cache + app checks
- JIT funding instrumented: latency, approval/decline counters
- Circuit breaker trip counter with chain tags
- Grafana dashboard: 8 panels across JIT Funding, API, Web3/Privacy

### Mobile App Compatibility
- API compatibility audit: 97/103 endpoints compatible
- Fixed 6 route mismatches: notifications path/method, relayer method, auth prefix, device routes
- All route aliases added without breaking existing endpoints

### Smoke Test Suite
- 36 E2E smoke tests across 5 files: health, auth, API, features, payments
- Lightweight SmokeTestCase (no DB migrations)
- Payment protocol discovery validation

### Partner Onboarding
- Partner Integration Guide with SDK quickstart, protocol comparison, webhook setup
- 5-phase onboarding checklist (14-day timeline)

### Security Audit Preparation
- Pentest scope document: full attack surface inventory (~1,360 routes, 40 GraphQL schemas)
- STRIDE threat model for 5 critical flows
- 15 prioritized findings (2 Critical, 4 High)
- Automated scan: zero CVEs, no leaked secrets, no dd()/dump()

---

## Version 7.1.1 — Security Hotfix (RELEASED)

**Release Date**: March 29, 2026
**Theme**: Critical Security Fixes from Threat Model

### JIT Funding TOCTOU Race Condition (Critical)
- Wrapped balance check + hold creation in `DB::transaction()` with `lockForUpdate()`
- Prevents double-spending via concurrent authorization requests
- Demo mode bypasses locking (no real account rows)

### Webhook SSRF Prevention (Critical)
- `UrlValidator::validateExternalUrl()` blocks private IPs, cloud metadata, loopback
- Enforces HTTPS in production
- Integrated into WebhookController (store/update) and AgentWebhookService
- 14 unit tests for all rejection/acceptance cases

---

## Version 7.2.0 — Standards & Compliance Foundation (RELEASED)

**Release Date**: March 30, 2026
**Theme**: Close traditional banking infrastructure gaps — ISO standards and Open Banking standards support

Based on competitive analysis of 19 worldwide open-source core banking platforms (Apache Fineract, Moov, Open Bank Project, Hyperswitch, Rafiki, Mojaloop, Galoy, and commercial platforms). FinAegis leads in Web3/DeFi/ZK/PQC; these gaps are in traditional banking infrastructure.

### ISO 20022 Message Engine (New Domain)
- 8 message type DTOs: Pain001, Pain008, Pacs008, Pacs002, Pacs003, Pacs004, Camt053, Camt054
- MessageParser — XML-to-DTO with namespace-aware parsing
- MessageGenerator — DTO-to-XML generation
- MessageValidator — 5-step validation (well-formed XML, namespace, enabled family, size, required fields)
- MessageRegistry — type-to-class mapping with namespace detection
- REST API: `/v1/iso20022/{validate,parse,generate,supported-types}`
- GraphQL: `iso20022Validate` mutation, `iso20022SupportedTypes` query
- UETR (Unique End-to-End Transaction Reference) for cross-border tracking

### Open Banking module modelled on PSD2 requirements (New Domain) — it does not by itself make a deployment compliant
- PSD2-style consent lifecycle: create → authorize → use → expire/revoke
- AISP-style account-information flows — consent-gated account/balance/transaction access
- PISP-style payment-initiation flows — consent-gated payment initiation
- TPP Registration Service — Third-Party Provider management with certificate validation
- Berlin Group NextGenPSD2 format adapter
- UK Open Banking format adapter
- ValidateTppCertificate middleware — eIDAS/QWAC certificate validation
- EnforceConsent middleware — consent-based access control
- REST API: 11 endpoints under `/v1/open-banking/`
- GraphQL: 2 queries + 3 mutations for consent management
- 3 models (Consent, TppRegistration, ConsentAccessLog) with migrations

### ISO 8583 Message Processor (New Domain)
- MessageCodec — encode/decode ISO 8583 bitmap-based messages
- FieldDefinitions — 25 standard fields (PAN, amount, STAN, terminal/merchant IDs, etc.)
- Bitmap — primary (64-bit) and secondary (128-bit) with hex encode/decode
- AuthorizationHandler — 0100→0110 auth request/response with PAN/amount validation
- ReversalHandler — 0400→0410 reversal processing
- SettlementHandler — 0500→0510 settlement batch processing
- REST API: `/v1/iso8583/{authorize,reverse,settle}`
- Integration point with CardIssuance domain for spend limit enforcement

### Statistics
- 3 new domains, ~51 files, 94 tests, 439 assertions
- PHPStan Level 8 — zero errors
- All features opt-in via config flags (ISO20022_ENABLED, OPEN_BANKING_ENABLED, ISO8583_ENABLED)

---

---

## Version 7.3.0 — Payment Rails (RELEASED)

**Release Date**: March 30, 2026
**Theme**: US payment rails, SEPA enhancement, intelligent routing, and Interledger interoperability

### US Payment Rails (New Domain: PaymentRails)
*Reference implementations at the message/logic layer — not live scheme connectivity or settlement.*
- **ACH** — NACHA file generation/parsing, originate credits/debits, same-day ACH, return processing (R01-R29)
- **Fedwire** — Real-time gross settlement with callback processing
- **RTP** — The Clearing House Real-Time Payments with Request-for-Payment
- **FedNow** — ISO 20022 native instant payments using Pacs008/Pacs002 from v7.2.0
- PaymentRailRouter — Intelligent dispatch to optimal rail
- 4 enums, 3 models, 3 migrations

### SEPA Enhancement (extend Banking domain)
- SEPA Direct Debit — mandate lifecycle, DD collection with ISO 20022 Pain008
- SEPA Credit Transfer — SCT and SCT Inst using Pain001/Pacs008
- SepaMandate model with 36-month expiry

### Intelligent Payment Routing
- ML-style weighted scoring (success rate 30%, latency 20%, cost 25%, availability 15%, urgency 10%)
- Atomic outcome recording, failover chains, operating hours, decision audit logging

### Interledger Protocol (New Domain)
- ILP Connector, Open Payments (GNAP), Cross-currency Quotes, Address Resolver
- REST API (7 endpoints) + GraphQL (3 queries + 3 mutations)

### Statistics
- 2 new domains + 1 extended, ~80 new files, 174 tests, 432 assertions

---

## Version 7.4.0 — Accounting & Infrastructure (RELEASED)

**Release Date**: March 30, 2026
**Theme**: Double-entry ledger engine with pluggable drivers for financial accounting

### Double-Entry Ledger Engine (New Domain)
- **LedgerService** — Post journal entries with double-entry invariant enforcement (bcmath precision), entry reversal
- **ChartOfAccountsService** — Account hierarchy (21 default accounts across 5 types), CRUD, seed command
- **EloquentDriver** — MySQL-backed default driver with balance, trial balance, and account history queries
- **TigerBeetleDriver** — Optional high-throughput driver via TigerBeetle HTTP API, graceful fallback when unreachable
- **PostingRuleEngine** — Auto-posting from domain events via configurable rules (event.amount expressions)
- **ReconciliationService** — Compare GL vs domain balances, flag discrepancies, resolution workflow
- **PostGlEntryListener** — Event listener for auto-posting GL entries from any domain event
- Config-driven driver swap: `LEDGER_DRIVER=eloquent|tigerbeetle`

### Models & Migrations
- LedgerAccount (code, name, type, parent hierarchy)
- JournalEntry + JournalLine (double-entry pairs with debit/credit amounts)
- PostingRule (event-triggered auto-posting rules)
- ReconciliationReport (GL vs domain balance comparison)

### API
- REST: 8 endpoints under `/v1/ledger/` (accounts, balances, entries, trial balance, reconciliation)
- GraphQL: 3 queries + 3 mutations with LedgerAccount, JournalEntry, TrialBalanceEntry types

### Statistics
- 1 new domain, ~35 new files, 60 tests, 175 assertions

---

## Version 7.5.0 — Market Expansion & Developer Experience (RELEASED)

**Release Date**: March 30, 2026
**Theme**: Full MFI suite for microfinance institutions + developer experience enhancements

### Full Microfinance Suite (New Domain)
- **Group Lending** — Joint liability groups, center hierarchy, meeting management with frequency-based scheduling
- **Loan Provisioning** — classification modelled on IFRS categories (standard/substandard/doubtful/loss), configurable rates and thresholds, batch reclassification
- **Share Accounts** — Cooperative shares with purchase/redeem, dividend calculation and distribution
- **Teller Operations** — Cashier vault management, cash-in/cash-out with balance guards, reconciliation
- **Field Officer** — Territory assignment, collection sheet generation, mobile sync
- **Savings Products** — Dormancy detection (configurable thresholds), simple and compound interest calculation
- 5 enums, 8 models, 8 migrations, 6 services
- REST API (14 endpoints), GraphQL (3 queries + 5 mutations), 3 artisan commands

### Developer Experience (Option A+)
- **Sandbox Provisioning** — Isolated sandbox environments with 3 seed profiles (basic/full/payments)
- **Sandbox Reset** — Clean state reset with re-seeding
- **Webhook Testing** — Test payload generation for 5 event types, webhook replay with HMAC signatures
- **Webhook Delivery Routes** — Event listing, test payload, delivery log endpoints
- **API Key Management** — CLI commands: `partner:api-key:{create,rotate,revoke,list}`
- **Sandbox CLI** — `partner:sandbox:{create,reset}` with profile selection

### Mobile Compatibility Fixes
- GET /v1/wallet/balances: added `balance_formatted` and `change_24h` fields
- GET /v1/commerce/payment-requests/{id}: added nested `merchant` object

### Statistics
- 1 new domain + 2 extended, ~60 new files, 150+ tests

---

## Version 7.6.0 — Security Hardening (RELEASED)

**Release Date**: March 30, 2026
**Theme**: Complete threat model remediation + CI compatibility

### Threat Model — All 15 Findings Resolved
Findings #1-2 fixed in v7.1.1, findings #3-15 fixed in this release:

| # | Finding | Severity | Fix |
|---|---------|----------|-----|
| 3 | Bridge quote tampering | High | Server-side quote cache with 60s TTL, client sends quote_id only |
| 4 | ZK temp files persist on crash | High | try/finally cleanup with @unlink() |
| 5 | OB session-based state (fixation risk) | High | Cache-based nonce with 10-min TTL, single-use via Cache::pull() |
| 6 | ZK proof CPU exhaustion | High | Counting semaphore (3 slots default) via Cache::lock() |
| 7 | Tenant bypass via public static | Medium | Private property + controlled setter with audit logging |
| 8 | Coinbase/Paysera webhook replay | Medium | Delivery ID dedup cache (24h window) |
| 9 | No per-card JIT rate limiting | Medium | RateLimiter::attempt() per card token (10/min default) |
| 10 | Bridge sender unverified | Medium | BlockchainAddress ownership check before bridge execution |
| 11 | No HTTPS on outbound webhooks | Medium | HTTPS enforcement in production |
| 12 | Webhook payload leak | Medium | PayloadSanitizer strips sensitive field patterns |
| 13 | Circuit file integrity unchecked | Medium | SHA-256 manifest verification + zk:verify-circuits command |
| 14 | No bridge value limits | Low | Configurable per-tx/daily limits with atomic counters |
| 15 | Marqeta HMAC optional | Low | Production boot warning + health check integration |

### CI Compatibility
- Upgraded to PHPCS v4.0.1 (matches CI)
- Fixed all auto-fixable errors
- Zero PHPCS errors locally and in CI

*Document Version: 7.6.0*
*Created: January 11, 2026*

---

## Version 7.7.0 — Deployment Configuration (RELEASED)

**Release Date**: 2026-03-29
**Theme**: Helm chart alignment, card settings API, production environment review, benchmark tooling

### Helm Chart Update
- Bumped `appVersion` from `7.0.0` to `7.7.0`
- Bumped chart `version` from `1.0.0` to `1.7.0`
- Updated production image tag in `values-production.yaml` to `7.7.0`

### Card Settings API (PATCH /v1/cards/{cardId})
- New `update` method on `CardController` accepting `network_preference`, `nickname`, `notifications_enabled`
- Route registered in `app/Domain/CardIssuance/Routes/api.php` under auth:sanctum middleware
- OpenAPI/Swagger annotations included for API documentation generation

### Production Environment Review
- Added 7 missing env var groups to `.env.production.example` and `.env.zelta.example`:
  - `ISO20022_ENABLED`, `ISO20022_FAMILIES` (v7.2.0)
  - `OPEN_BANKING_ENABLED`, `OPEN_BANKING_STANDARD` (v7.2.0)
  - `ISO8583_ENABLED` (v7.2.0)
  - `ACH_ENABLED`, `FEDWIRE_ENABLED`, `RTP_ENABLED`, `FEDNOW_ENABLED` (v7.3.0)
  - `ILP_ENABLED` (v7.3.0)
  - `LEDGER_DRIVER` (v7.4.0)
  - `MFI_ENABLED` (v7.5.0)

### Benchmark Commands
- **`benchmark:ledger`** — GL posting throughput; posts N journal entries, reports entries/second. Usage: `php artisan benchmark:ledger --count=1000`
- **`benchmark:payment-rails`** — ISO 8583 codec round-trip throughput; encode+decode N messages, reports ops/second. Usage: `php artisan benchmark:payment-rails --count=5000`

### Deployment Configuration Scan
- Confirmed zero `env()` calls outside config files in all 7 new domains (ISO20022, OpenBanking, ISO8583, PaymentRails, Interledger, Ledger, Microfinance)
- All new domain configs default to `enabled => false` — safe for zero-config production deployments

### Security Audit Scope Update
- Updated `docs/SECURITY_AUDIT_SCOPE.md` from v7.0.0 to v7.7.0
- Added all 7 new domains (v7.2–v7.5) to in-scope section with attack surface notes
- Added 8 new pentest items (P1: ISO 20022 XXE, Open Banking consent, ISO 8583 bitmap overflow, ACH routing; P2: ledger invariant bypass, MFI vault imbalance, ILP relay trust, TigerBeetle fallback)
- Updated domain module count: 49 → 56 bounded contexts

### Statistics
- 2 new Artisan commands, 7 env var groups added, Helm chart updated, 1 new API route

*Document Version: 7.7.0*
*Created: January 11, 2026*
*Updated: 2026-03-29 (v7.7.0 Deployment Configuration)*
*Updated: March 30, 2026 (v7.6.0 Security Hardening)*

---

## Version 7.8.0 — Standards & Compliance Tooling (RELEASED)

**Release Date**: March 30, 2026
**Theme**: Consolidated release of v7.2-v7.7 feature development + website content

### Delivered Features
- 7 new domains: ISO 20022, Open Banking (modelled on PSD2), ISO 8583, PaymentRails, Interledger, Ledger, Microfinance
- 3 extended domains: Banking (SEPA DD, intelligent routing), FinancialInstitution (sandbox), Webhook (payload sanitizer)
- Website: 8 new feature cards, 7 feature inner pages, professional copywriting pass
- Mobile: Device attestation wiring, recovery shard improvements
- npm audit clean, Railgun bridge patched
- PRs #863-#872

### Statistics
- 10 domains added/extended, 8 feature pages, 7 feature cards

---

## Version 7.8.1 — Website Polish (RELEASED)

**Release Date**: March 31, 2026
**Theme**: Public-facing website cleanup and consistency pass

### Delivered Features
- GCU page migrated to layouts.public with unified brand design
- Platform page: removed duplicate module cards, linked to features
- Public changelog page added at /changelog with v7.0-v7.8 timeline
- /features/gcu 301 redirects to /gcu
- Sitemap updated, footer updated

---

## Version 7.8.2 — Backend Fixes & Developer Portal (RELEASED)

**Release Date**: April 1, 2026
**Theme**: Infrastructure fixes and developer portal improvements

### Delivered Features
- API registration no longer blocked by Fortify admin gate (mobile users can always register)
- CRON expression fix: fraud.batch.schedule 'hourly' → '0 * * * *'
- Log rotation: stack channel defaults to daily (14-day retention)
- Developer portal: honest SDK install commands, standardized naming, OpenAPI link
- Rate limits consolidated, Hello World in quick start
- Marqeta HMAC downgraded to debug (sandbox-only)
- CORS: X-Tenant-ID header allowed
- Migration FK fix: consents.tpp_id type mismatch

---

## Version 7.8.3 — GoPlus/OFAC Address Screening (RELEASED)

**Release Date**: April 2, 2026
**Theme**: Compliance address screening

### Delivered Features
- GoPlus Security API integration for on-chain address risk scoring
- OFAC SDN list screening for Solana and EVM addresses
- Address screening middleware for wallet operations

---

## Version 7.8.4 — Solana Address Generation & Pre-Release Cleanup (RELEASED)

**Release Date**: April 3, 2026
**Theme**: Solana ed25519 address generation and pre-release cleanup

### Delivered Features
- Solana ed25519 address generation for wallet domain
- Pre-release cleanup and stabilization

---

## Version 7.9.0 — Solana Balances, Helius Webhooks & SEO Overhaul (RELEASED)

**Release Date**: April 4, 2026
**Theme**: Solana wallet integration, push notifications, and platform polish

### Delivered Features
- Solana wallet balances wired to `/wallet/balances` endpoint
- Helius webhook integration for real-time Solana transaction processing
- Alchemy Solana RPC migration
- FCM push notifications for transaction events
- 181 PHPStan fixes across the codebase
- SEO overhaul across all public-facing pages
- HeliusTransactionProcessor extraction for cleaner webhook handling
- Duplicate processing prevention per address in Helius webhook
- Helius API key restored as query param (their API requires it)

---

## Version 7.10.0 — Webhook Architecture Refactor + Mobile Backend Handover ✅ COMPLETED

**Release Date**: April 7, 2026
**PR**: #902
**Theme**: Webhook infrastructure hardening, paid KYC, Stripe Bridge ramp, and mobile backend handover

### Delivered Features
- Webhook Infrastructure: Per-user DB-stored webhooks (AlchemyWebhookManager), encrypted signing keys, 100K address sharding, SmartAccountObserver auto-registration
- Webhook Hardening: Async queue processing (ProcessAlchemyWebhookJob, ProcessHeliusWebhookJob), unique (tx_hash, chain) constraint, Cache-based dedup, spam filter, reorg detection
- Card Waitlist: POST join (race-safe with lockForUpdate) + GET status endpoints
- Paid KYC Verification: 3 payment methods (wallet deduction, Stripe card, IAP), VerificationPayment audit table, StripeKycWebhookController
- RequireKycVerification Middleware: Blocks Level 0 users from financial endpoints
- Stripe Bridge Ramp: Replaces Onramper — StripeBridgeService, generic RampWebhookController (provider-agnostic), async webhook processing
- Security: bcmath for all fiat amounts, encrypted stripe_client_secret, webhook replay protection, IAP production gate
- Pre-existing fixes: LedgerDriverInterface binding, CrossChain test auth, PimlicoBundler enum count

### Stats
- 66 files changed, +4,739/-1,441 lines, 5 migrations, 2 queue jobs, 4 controllers, 1 middleware

---

## Version 7.10.1 — Stripe Bridge Ramp Hardening (RELEASED)

**Release Date**: April 13, 2026
**Theme**: Hardened Stripe Crypto Onramp integration and platform-generic ramp abstraction

### Delivered Features
- Working Stripe Crypto Onramp signature verification (HMAC-SHA256 with `t=<ts>,v1=<hmac>` parsing)
- Race-safe webhook processing with `DB::transaction()` + `lockForUpdate()` + terminal-state idempotency
- Platform-generic `RampProviderInterface` with `normalizeWebhookPayload()` and signature validation
- Lazy `RampProviderRegistry` with factory closures (no fake credentials needed for inactive providers)
- Parameterized provider-contract test suite + non-custody regression test
- Removed legacy `StripeBridgeWebhookController` (single `/api/v1/ramp/webhook/{provider}` entry point)

---

## Version 7.10.2 — Deployment Pipeline Fix (RELEASED)

**Release Date**: April 13, 2026
**Theme**: First deployable release since v7.10.0

### Delivered Features
- Deploy workflow OOM fix: unit tests now run in batched PHP processes via `bin/pest-batch`
- `BackpressureHandlerTest` isolation: array cache driver in pre-deployment validation
- `.env.example` / `.env.zelta.example` dotenv parse errors fixed (unquoted whitespace values)
- No runtime code changes — CI infrastructure only

---

## Version 7.10.3 — Onboarding Welcome Modal Fix (RELEASED)

**Release Date**: April 14, 2026
**Theme**: Unblock new-user registration by removing broken tour stub

### Delivered Features
- Removed broken `startTour()` JS stub that threw `TypeError` on every new registration
- Stripped dead "Take Tour" header button and `startOnboarding()` `.catch` fallback
- Blade-only fix — no backend, migration, or config changes

---

## Version 7.10.4 — Frontend Security Patch (RELEASED)

**Release Date**: April 14, 2026
**Theme**: Close critical and high npm audit findings in devDependencies

### Delivered Features
- Bumped `axios` ^1.13→^1.15 closing 5 critical SSRF advisories (GHSA-3p68-rc4w-qgx5)
- Bumped `vite` ^6.4.1→^6.4.2 closing 1 high path traversal advisory
- Both packages are dev/build-time only — no runtime code changes
- Audit: Critical 5→0, High 1→0

---

## Version 7.10.5 — npm Dependency Sweep (RELEASED)

**Release Date**: April 14, 2026
**Theme**: Semver-safe npm update and lockfile dedup

### Delivered Features
- `npm update` within existing `package.json` ranges, lockfile shrank ~500 lines
- Notable: `autoprefixer` 10.4→10.5, `postcss` 8.5.8→8.5.9, `@ledgerhq/hw-transport-webusb` 6.32→6.33
- Cleared remaining moderate npm audit advisory (`follow-redirects` transitive dedup)
- Audit: Moderate 1→0

---

## Version 7.10.6 — Composer Dependency Sweep (RELEASED)

**Release Date**: April 14, 2026
**Theme**: 230 semver-safe Composer package upgrades

### Delivered Features
- 230 packages upgraded within existing `composer.json` ranges (zero range edits)
- Notable: `laravel/framework` 12.55→12.56, `phpstan` 2.1.42→2.1.47, `php-cs-fixer` 3.94→3.95, `aws/aws-sdk-php` 3.373→3.379
- 6 PHPStan errors fixed (surfaced by Larastan 3.9.5 rule tightening)
- php-cs-fixer 3.95.1 repo-wide reformat (65 files, whitespace-only)
- Zero security advisories

---

## Version 7.10.11 — Reviewer / Demo Account Provisioning (RELEASED)

**Release Date**: April 24, 2026
**Theme**: Scoped, audited account bypasses for app-store reviewers, partner demos, and internal QA personas

### Delivered Features
- New `app/Domain/AccountProvisioning/` domain with `account_flags` table, `AccountProfile` interface, and `ReviewerAccountProfile`.
- Four operator-only CLI commands: `account:provision-reviewer`, `account:list-reviewers`, `account:disable-reviewer` (with `--all-expired` / `--re-enable`), `account:purge-reviewer`.
- Scoped, audited security bypasses at five existing enforcement points (device attestation, rate limits, sanctions screening, notifications, KYC level). Each hit emits `bypass.fired` with user + bypass name.
- Sanctions screening bypass plumbing complete: `?int $userId` is now threaded from `KycVerificationRequest` through `AgentKycWorkflow` into `PerformAmlScreeningActivity::execute()`, so the `bypass_sanctions_screening` flag fires for reviewer accounts at runtime.
- Daily scheduled sweep at 00:10 UTC auto-disables expired reviewer accounts; 60-day default / 90-day hard cap.
- Operator runbook at `docs/operations/reviewer-accounts.md`; security model at `docs/security/account-flags.md`.

---

## Version 7.10.8 — Public SDK Distribution (RELEASED)

**Release Date**: April 19, 2026
**Theme**: Every SDK and the CLI now install from public registries for the first time

### Delivered Features
- Public registry install commands (first real releases): `npm install -g @finaegis/cli`, `npm install @finaegis/sdk`, `pip install finaegis`, `composer require finaegis/payment-sdk`, `composer require finaegis/php-sdk`
- npm scope migration `@zelta/*` → `@finaegis/*` (the `@zelta` scope was owned by a third party on npm, so prior references were aspirational). Brand name "Zelta" unchanged in UI; PSR-4 namespaces (`Zelta\\`, `FinAegis\\`) and CLI binary name (`zelta`) unchanged
- Packagist vendor migration `zelta/*` → `finaegis/*` for the two PHP packages
- New `.github/workflows/monorepo-split.yml` using splitsh/lite to auto-mirror `packages/zelta-{sdk,cli}/` and `sdks/php/` into dedicated Packagist-readable repos (`github.com/FinAegis/{payment-sdk,cli,php-sdk}`) on every main push and release tag
- CLI release workflow hardened: Box 2 installer replaced with direct PHAR download from box-project/box (#937), PHAR now bundles `vendor/` so Symfony Console is present at runtime (#939), npm version field is valid semver (#936), PHAR artifact now plumbed correctly between `build-phar` and `publish-npm` so the npm tarball actually contains the binary (#936), splitsh/lite pinned to v1.0.1 (#940), cross-repo PAT push fixed (#941)
- Zero breaking API changes — library method signatures, return types, and public interfaces unchanged

---

## Version 7.10.7 — Safe-Major Composer Trio (RELEASED)

**Release Date**: April 15, 2026
**Theme**: Three deferred major-version Composer upgrades judged safe to take

### Delivered Features
- `laravel/tinker` v2→v3 (dev REPL, requires PHP 8.4 — already there)
- `resend/resend-php` v0→v1 (stable release, bounded to Resend mail adapter)
- `darkaonline/l5-swagger` v10→v11 (pulls in swagger-php v5, dev tooling)
- Fixed pre-existing OpenAPI annotation misattachment in `X402StatusController` (surfaced by swagger-php v5 strictness)
- Zero security advisories, zero runtime behaviour changes

---

## Version 7.11.0 — Public MCP Server (April 2026)

**Theme**: Anthropic-spec public Model Context Protocol server at `https://mcp.zelta.app/mcp`

### Delivered Features
- Public MCP server (protocol `2025-11-25`) over streamable HTTP, JSON-RPC 2.0
- 12-tool v1 catalog + 4 read-context resources, all reusing the existing internal MCP tool framework via `McpToolAdapter`
- 10 OAuth scopes with intentional `transactions:read` / `sms:send` splits for finer consent
- OAuth 2.1 + RFC 7591 Dynamic Client Registration + RFC 9728 Protected Resource Metadata + RFC 8252 native-app loopback
- Per-token daily spending limits ($500/24h default, slider on consent screen) enforced by a synchronous saga (reserve → exec → release-on-failure) with bcmath major→minor conversion
- Atomic Redis SET-NX idempotency lock (300s default TTL) closes the TOCTOU double-charge race on concurrent retries
- DCR redirect-uri allowlist (loopback IPs + reverse-DNS native schemes only — no `http://localhost`, no `javascript:` / `data:` / `file:`) and reserved client-name brand policy
- `@finaegis/mcp` npm wrapper (TypeScript) so stdio-only clients (Claude Desktop, Cursor, Continue.dev) can talk to the remote server; OAuth flow + keytar persistence + transparent transport-error envelopes
- Filament admin resources for OAuth clients, tool invocations, and active sessions (kill / revoke from the UI)
- Audit log on `mcp_tool_invocations` with settlement attribution feeding the regulatory / AML pipeline

### Post-Launch Polish (April 30)
- `@finaegis/mcp` v0.1.6 with styled Zelta-branded OAuth callback pages and file-based token storage (no keytar dependency)
- Brand polish on auth surfaces — login page, application logo, and footer no longer hard-code "FinAegis"; production reads `config('brand.name')` end-to-end (PR #997)
- Non-admin users hitting `/admin` redirect to `/dashboard` with a flash error instead of a bare 403 (`App\Filament\Http\Middleware\RedirectNonAdmins`, PR #998)
- Module-aware widget visibility — Filament widgets gain `WidgetRespectsModuleVisibility` matching the existing resource gating; production scope via `ADMIN_MODULES` (PR #999)
- Production env hygiene — `SHOW_PROMO_PAGES=false` and `ADMIN_MODULES` guidance default in `.env.production.example` and `.env.zelta.example`
- Auto-discovery for `app/Domain/*/Console/Commands/` via `bootstrap/app.php` (fixes intermittent scheduled-command "namespace not found" errors)

---

## Version 7.22.0 — Truthful Answers (December 2026)

**Theme**: The platform says plainly when it cannot do something. Many places that answered with sample data, or that reported work which had not happened, are corrected.

### Changed
- In production, the decentralised finance and cross-chain modules refuse a request when they have no live connection (#1507).
- Laravel Cashier 16 (#1509), Predis 3 (#1512) and Behat 4 (#1513) replace the older major versions.

### Removed
- Six GraphQL mutations that could not do their work (#1508).

### Fixed
- About twenty known bugs in voting, fraud monitoring, exchange rates, baskets, GraphQL and the admin panel (#1508).
- The page for card deposits works for customers with a saved card, and Stripe gets whole cents (#1509).
- Three REST endpoints answer `501` instead of saying that work started (#1510).

---

## Version 7.21.1 — Security Updates (December 2026)

**Theme**: The packages have no known problem of high or critical severity, and the automatic check stops a change that brings one.

### Security
- The PHP and JavaScript packages are updated (#1505). FinAegis needs PHP 8.4.1 or newer.
- The security check counts the problems it finds and stops the change (#1505).

### Fixed
- The fee estimate for USDT on TRON uses the current energy price, a contribution from outside the team (#1502).

---

## Version 7.21.0 — PostgreSQL Is a Supported Database (December 2026)

**Theme**: A new installation can run on PostgreSQL, MySQL or MariaDB, and the test suite runs on all three.

### Added
- FinAegis can be installed on PostgreSQL 15 and newer, with Docker Compose, the Helm chart values and the installation, backup and restore guide (#1500). There is no tool that moves an existing installation from MySQL or MariaDB.
- The tests on MariaDB and PostgreSQL are required before a change is merged (#1500).

### Fixed
- Composing and splitting a basket work, and both are one ledger posting (#1499).
- A new transfer returns the identifier of the booked transfer (#1499).
- The Docker setup starts, and the home page opens with the example settings (#1500).

---

## Version 7.20.16 — Money History, Reports and PostgreSQL (December 2026)

**Theme**: Pages and reports that were always empty show the booked movements, and PostgreSQL answers like MariaDB.

### Added
- The audit log records changes of fraud rules, and compliance staff can download the evidence of a fraud case (#1495).
- Handwritten queries give the same answer on every database (#1494). On PostgreSQL, searches, email addresses and referral codes ignore letter case (#1497). PostgreSQL is not a supported database yet.

### Fixed
- The account history, the transfer endpoints, the compliance reports and the admin charts read the movements that the ledger booked (#1496).
- The scheduled compliance reports cover the last finished day or month (#1496).
- The account owner gets the earlier risk rating back when a fraud verdict was wrong (#1495).
- The GraphQL mutation `createBasket` works without a type (#1497).

---

## Version 7.20.15 — Fraud Tools, Polls and the First PostgreSQL Steps (December 2026)

**Theme**: Tools that staff could not use work again, records are safer, and the platform starts to run on PostgreSQL.

### Added
- All migrations run on PostgreSQL, and a schema check compares them with MariaDB (#1485). Identifiers, caught database errors and row locks behave as on MySQL and MariaDB (#1487, #1492). PostgreSQL is not a supported database yet.
- The OpenSanctions data can be used as a fourth sanctions list. It is off and needs a licence (#1482).

### Fixed
- An asset with settlements, transfers, exchange rates or basket parts can no longer be deleted (#1488).
- Governance polls can be completed, and the real-time fraud check runs to the end (#1490).
- Compliance staff can use the fraud rule, case and score endpoints (#1491).

### Changed
- Account balances can no longer be edited by hand in the admin panel (#1490).
- The zelta.app page offers the Android app on Google Play and no longer says that crypto can be bought in the app (#1486, #1489).

---

## Version 7.20.14 — Sanctions Controls for SEPA (December 2026)

**Theme**: SEPA sanctions screening follows a legal review of 2026-12-18. Everything stays off until SEPA is switched on.

### Changed
- Customers are screened by the name and birth date from their identity check, and SEPA opens only after a completed identity check (#1467).
- Screening finds more spellings, reads the purpose text, checks instant payments outside the European Union and holds payments to countries under a restrictive measure (#1468).
- A confirmed match freezes the whole customer on every channel, and the evidence is kept after the account is deleted (#1469). Wallet sends to and from a held customer are refused (#1479).
- Releasing money and clearing a match need a second person with the compliance officer role (#1470). Clearances are reviewed when the list entry changes and every year (#1471).
- Customer texts stay neutral while a check is open, and checks have deadlines (#1472). Every hold gets a report task with a Lithuanian deadline, an evidence pack and an on-call page (#1473). Money whose freeze was confirmed is released only with the authority's authorisation (#1474).
- The European Union list is imported every hour, and designations can be entered by hand (#1475). Customers can ask for the records of their checks (#1476). The United Nations and Lithuanian lists are added (#1477). Business customers are screened with their owners, managers and representatives (#1478).
- Payments with companies under the transaction ban of Annex XIX are refused instead of frozen, and SEPA stays closed to citizens and residents of Russia unless a compliance officer records an exemption (#1480).

---

## Version 7.20.13 — Operations Checks and the Payee Name Check (December 2026)

**Theme**: Operators learn about a stopped job before customers do, and the payee name check follows a legal review.

### Added
- `GET /api/v1/ops/health` answers an external monitor with the state of the database, the cache, the scheduler, the queues, failed jobs, the nightly backup, the nightly balance check, the Solana fee payer, waiting sends and card operations that need an operator. It answers only with the `X-Ops-Token` header and returns 503 when a check fails (#1463).
- The scheduler, the nightly backup and the nightly balance check record each run and ping their heartbeat URLs. Admin → System → Operations shows the same checks (#1463).

### Changed
- The SEPA payee name check shows the name from the holder's latest completed identity check, never the display name. Checks have per-minute and daily limits; a payment past them is not stopped but gets "not possible". Each check is logged without names, and new IBANs get random account numbers (#1465).
- The zelta.app cookie and privacy policies claim only what the site does (#1462).

### Fixed
- The API root names the brand of the deployment and the API version v1 (#1464).

---

## Version 7.20.12 — Limits on Opening Solana Receiver Accounts (December 2026)

**Theme**: Dust sends no longer make the Solana sponsor pay rent again and again.

### Security
- From 13 to 18 December 2026, scripted accounts sent dust to a receiver that closed its token account after each send and kept the rent. The sponsor now opens a receiver account only for a send of at least 1 USDC or USDT, never again once a send reached that receiver with that token, and only for an account older than 7 days or with at least 1 in Solana deposits (#1460).
- The daily caps default to 1 opening per person and 10 overall. The shared unit is taken only right before the broadcast, so prepared sends that are never submitted cannot use up the day for everyone (#1460).

### Changed
- Any wallet send below 0.01 is refused with 422 `SEND_AMOUNT_TOO_SMALL` (#1460).

---

## Version 7.20.11 — Solana Batches with Tiny Amounts (December 2026)

**Theme**: One odd transfer no longer hides the others that arrive with it.

### Fixed
- Helius sends a tiny token amount as a number like 1.0E-6, and bcmath refused it. The whole webhook batch then failed, and the other transfers in it never reached the activity feed or the phone. The amount reader now expands such numbers and keeps plain decimal strings and integers exact (#1458).

---

## Version 7.20.10 — Less Card Data and the Company Name (December 2026)

**Theme**: We keep only the card application details that we use, and ordinary text names the company the way the owner prefers.

### Changed
- The zelta.app footer and home page and the investor page on finaegis.org name the company as "Aegis Brightsmark Capital". The legal texts keep the registered name "Aegis brightsmark capital, MB". The setting `BRAND_COMPANY_NAME` holds the name for ordinary text (#1455).

### Removed
- A data migration deletes the date of birth and the address that Lepo card applicants gave before the shorter card form, and Telescope's records of card applications. Saving a Lepo cardholder drops them as well (#1456).
- Telescope no longer records the card application request, on the main host and on the api. host (#1456).
- The zelta.app privacy notice no longer says that we keep these details (#1456).

---

## Version 7.20.9 — Legal Texts Match the Sites (December 2026)

**Theme**: The cookie policy and the privacy texts say only what the sites really do.

### Fixed
- The zelta.app cookie policy lists only the cookies that the site sets. Seven entries for cookies that were never set are gone, and the real cookies are listed with their real lifetimes (#1453).
- The zelta.app privacy notice lists the card application details of the shorter card form, and says that earlier applicants keep what they gave (#1453).
- The zelta.app privacy notice and the demo privacy policy say that the web server deletes its request records after at most 15 days (#1453 and the release PR).

---

## Version 7.20.8 — Cookie Consent, One Site Design and Card Fixes (December 2026)

**Theme**: The demo site asks before it loads analytics, says truthfully what it is and looks the same on every page. Card withdrawals and the card sign-up form follow what the card provider told us, and SEPA on Finventi gets the fixes from its review.

### Added
- A cookie banner with Google Consent Mode version 2. Google Analytics loads only after "Allow analytics", and a "Cookie settings" link opens the choice again (#1446).
- A SEPA section in the API reference, a regenerated Postman collection and a test that checks every Postman request against the routes (#1447).
- The example plugins are listed in the demo plugin marketplace through `PluginCatalogSeeder` and a demo-only data migration (#1447).
- `sepa:revoke-clearance`, and operator cases for a return we cannot match and for a Finventi payment we did not send (#1449).

### Changed
- One design across the public pages of finaegis.org, built from shared Blade components in `resources/views/components/site/` (#1451).
- The card sign-up form no longer asks for the date of birth or the address, and our own age check went away with the date of birth (#1450).

### Fixed
- The terms, privacy policy, cookie policy and account deletion page of the demo describe the demo truthfully (#1446).
- The x402 examples use `/api/v1/x402`, the OpenAPI server address is relative, and a switched-on plugin loads its code (#1447).
- A card withdrawal asks the card provider to send the USDC only after the exchanged USDC is available. The card details page keeps to the provider's limit of one request per card every 15 seconds (#1448).
- One payee check limit of 30 a minute per customer on every path, a back-off for names Finventi refuses on its payee check list, and bcmath for the instant payment limit and the US payment rails (#1449).

---

## Version 7.20.7 — SEPA on Finventi, Finished (December 2026)

**Theme**: The Finventi connector covers the whole life of a SEPA payment and the other rails Finventi offers. Every new part is off by default.

### Added
- SEPA recalls in both directions, with an operator queue, answer dates on the TARGET calendar and exactly one ledger debit when money is sent back (#1440, #1443).
- `sepa:finventi-reconcile` compares each day of payments with Finventi's own record every night and opens an operator case for each difference (#1440).
- Payments that Finventi holds for a second signature are shown as pending and can be approved by an admin through a separate signing client, or cancelled and refunded (#1440).
- Account registration with Finventi's Accounts API for each new SEPA IBAN, behind `SEPA_FINVENTI_REGISTER_ACCOUNTS` (#1440).
- SEPA Direct Debit collections and debits, SWIFT transfers in both directions and received T2 payments, each behind its own switch (#1439).
- Finventi's payee check list: with `SEPA_FINVENTI_VOP_DIRECTORY=true` our IBANs and holder names are kept on the list, so other banks can check a name against them (#1444).

### Changed
- `SEPA_VOP_PROVIDER=finventi` uses Finventi's separate payee check service with its own address and API client (#1444).
- Finventi payment ids are unique per tenant and environment, so a sandbox tenant and a production tenant can never mix their payments (#1440).

## Version 7.20.6 — Finventi Connector, a Correct Status Page and the FinAegis Home Page (December 2026)

**Theme**: FinAegis can reach SEPA through the Finventi payment platform, the status page reports the app interface correctly, and finaegis.org shows SEPA where visitors look.

### Added
- A second way to reach SEPA, through the Inventi Payment Platform (Finventi). It is off by default and is turned on with `SEPA_TRANSPORT=finventi` and the company's own Finventi credentials. Credit transfers, instant payments, signed status webhooks and the payee name check go through the Finventi API, while screening, statuses and ledger bookings stay the same (#1437).

### Changed
- The FinAegis home page has a new design that shows one SEPA payment step by step, and SEPA has its own link in the menu and the footer (#1430, #1431, #1432).
- SEPA is easier to find on the payment rails, features, compliance, FAQ and developer pages, and those pages describe the sanctions screening as it works (#1433).
- The demo site shows one small "Demo site" badge in the corner instead of a bar across the top and a second badge (#1435).

### Fixed
- The status page checks the app interface through the light health address instead of the status report itself, so a working interface no longer shows as having problems (#1436).
- The public pages count the domain modules from the code, so they say 62 instead of 61 (#1434).

## Version 7.20.5 — SEPA Customer Screening and the Zelta Fee Notice (December 2026)

**Theme**: SEPA screening follows Article 5d of the SEPA Regulation, and the Zelta Terms can announce new fees 30 days ahead.

### Changed
- Our own SEPA customers are checked against the sanctions list every day and right after every change to the EU list. Instant payments are no longer checked one by one. An ordinary payment to a listed name is held until an operator sends or refuses it (#1427).
- The Zelta Terms say correctly that money on the card can be sent back to your own wallet where the app offers it (#1428).

### Added
- The Zelta fee notice. From the notice day the Terms describe Zelta's fees and Zelta Pro, and zelta.app/prices lists every price. Nothing shows, and no fee is charged, without 30 full days of notice (#1428).

## Version 7.20.4 — EU Sanctions List for SEPA (December 2026)

**Theme**: SEPA payments can be screened against the EU consolidated sanctions list.

### Added
- A screening provider that imports the European Commission's free EU consolidated sanctions list every three hours and checks the other party of every SEPA payment against it. A similar name counts as a hit. A list not checked for 48 hours stops payments. It is off by default, and the demo keeps the made-up list (#1425).

## Version 7.20.3 — SEPA on the Public Pages (December 2026)

**Theme**: The public pages say what the SEPA connector does and what it has been tested against.

### Changed
- The payment rails page gives each part of the SEPA connector its status, lists what a company needs besides FinAegis, and links to the demo wallet. The ISO 20022, features, about and developers pages point to the connector (#1423).

## Version 7.20.2 — Sanctions Hits Are Frozen (December 2026)

**Theme**: Money from a person on a sanctions list is frozen, as EU sanctions rules require, instead of being sent back.

### Changed
- An incoming SEPA payment from a name on the sanctions list is accepted but kept off the customer's balance. It is never sent back, also not after a recall. Only a compliance decision releases it (#1421).

## Version 7.20.1 — SEPA in the Demo Wallet (December 2026)
**Theme**: A visitor of the demo can try SEPA payments in the web wallet.
### Added
- The wallet shows the account's IBAN and its SEPA payments. A payment can be sent after a payee name check and followed until it is done (#1419).
- A simulated bank can pay a visitor's own IBAN, with limits per person (#1419).

## Version 7.20.0 — SEPA Payments Against a Simulator (December 2026)
**Theme**: FinAegis can send and receive SEPA payments. It works against a built-in simulator of the Bank of Lithuania's CENTROlink system and is switched off by default.
### Added
- Lithuanian account numbers, ordinary SEPA transfers in and out, and the simulator (#1415).
- Instant payments, returns, recalls in both directions and an operator case queue (#1416).
- Daily statement reconciliation, a payee name check before sending, sanctions screening, and SEPA pages in the admin panel (#1417).
- The payment rails router sends SEPA payments through the new connector. The old service that never sent anything is removed (#1417).
- An operator can block an account (#1414).
### Fixed
- Card endpoints of providers that are switched off are closed (#1413).
- Card top-up amounts are whole cents, and app review accounts never pay the early-price fee (#1412).

## Version 7.19.36 — Early Prices and Pro Gifts (December 2026)
**Theme**: An operator can show Zelta's prices to chosen people before the start date and give Zelta Pro without a store purchase.
### Added
- Early prices for one person: the top-up fee applies to them and the app offers Zelta Pro, while both stay off for everyone else (#1410).
- Pro gifts for 1 to 24 months, shown in the app as a gift with its end date. A store purchase still works and replaces the gift (#1410).
- Both are in the admin panel and in the `pricing:early-prices` and `subscription:gift-pro` commands, with an audit row for each change.

## Version 7.19.35 — Card Price and Top-Up Fee, Switched Off (December 2026)

**Theme**: Zelta's card price and top-up fee are built. They stay off until the switch is turned on.

### Added
- **Top-up fee:** on the free plan, the first top-up of a card pays the 8.00 card price, and every top-up pays 0.5 %. Pro pays no Zelta fee (#1408).
- **One number everywhere:** the fee is decided once, in whole cents. The estimate, the top-up, the send quote and the signed send all carry it (#1408).
- **One fee send per top-up:** a second send for the same top-up is refused, so the card price is never paid twice (#1408).

---

## Version 7.19.34 — Google Play Push Check (December 2026)

**Theme**: Store notifications from Google Play are accepted only from our own push account.

### Security
- **Google Play pushes:** the signed token must name our push service account, with a verified email and Google as the issuer (#1406).

---

## Version 7.19.33 — Price List and Pro Plans (December 2026)

**Theme**: The app can read the plan prices, and store purchases record which Pro plan was bought. Pro stays hidden until the start date.

### Added
- **Price list:** public `GET /api/v1/pricing` for the free plan and Zelta Pro (#1404).
- **Pro switch:** `zelta_pro` in the mobile features answers live only after the start date (#1404).
- **Plans:** one, six and twelve months, from the Apple product or the Google base plan (#1404).

### Security
- **Local Docker:** MySQL and Redis listen on 127.0.0.1 only (#1401).

---

## Version 7.19.32 — Solana Sends to New Receivers (December 2026)

**Theme**: A Solana send reaches someone who never held the token, and the quote shows only what the sender pays.

### Fixed
- **Solana new receivers:** prepare opens the receiver's token account in the same transaction, paid by the sponsor (#1398).
- **Send quote:** the fee is what the sender pays, which is nothing today (#1398).

### Security
- **Sponsor cap:** at most 5 new receiver accounts per person and 200 in total per day (#1398).

---

## Version 7.19.31 — Non-Custodial Privacy and Cleaner Activity (December 2026)

**Theme**: The server no longer holds any RAILGUN key, and each EVM send shows once.

### Removed
- **RAILGUN custodial path:** the server-side seed, bridge, prover and delegated proving are gone (#1395).

### Fixed
- **Activity list:** an EVM send no longer shows twice when the deposit webhook arrives before the send is confirmed (#1396).
- **In-app purchases:** the checks expect the published app id `com.zelta.wallet` (#1394).

---

## Version 7.19.30 — Security Fixes and Working Solana Sends (December 2026)

**Theme**: Seven reported security findings are closed, and Solana sends work for every user.

### Security
- **Machine payments, x402, agent sign-in, agent wallets, loan repayments and the relayer:** seven findings from an outside researcher are fixed.

### Fixed
- **Solana sends:** the token account address now matches Solana's rule (#1393).

### Changed
- **Wallet prepare:** the answer tells the app enough to check what it signs.

---

## Version 7.19.29 — Fewer Server Errors (December 2026)

**Theme**: The MCP server works with a real sign-in, and pages that failed now answer properly.

### Fixed
- **MCP:** calls with a real OAuth token no longer fail (#1390).
- **Agent protocol, GraphQL merchants, subdomain pages and ramp webhooks:** no more server errors (#1390).

---

## Version 7.19.28 — Real Dollar Values in the Wallet (December 2026)

**Theme**: The wallet app shows what every token is worth.

### Fixed
- **Wallet balances:** WETH, WBTC and SOL are valued at Alchemy's ETH, BTC and SOL prices instead of 0 (#1388).

---

## Version 7.19.27 — Card Sends That Finish (December 2026)

**Theme**: Card sends respect the card provider's minimum; the reconciliation page works.

### Fixed
- **Card sends:** the estimate keeps sends at or above Lepo's 10 USDC minimum; an unload answer without amounts is checked against Lepo's records (#1386).
- **Admin:** the reconciliation reports page no longer answers with a server error (#1386).

---

## Version 7.19.26 — Card Pilot in the Admin Panel (December 2026)

**Theme**: Operators manage card pilot users without editing server settings.

### Added
- **Card pilot:** "Enable cards" and "Disable cards" in Admin → System → Users, and `cards:pilot list|add|remove|import-env`; each change is audited (#1384).

---

## Version 7.19.25 — Real Prices (December 2026)

**Theme**: Rates and costs use market prices, not the demo's made-up ones.

### Fixed
- **Exchange rates:** crypto from Alchemy's market prices, fiat from the European Central Bank; the mock is for the demo and tests only (#1382).
- **Gas cost counter:** Polygon, Solana, Base and Arbitrum fees priced at market prices (#1381).
- **finaegis.org:** the demo bar no longer covers the site menu (#1380).

---

## Version 7.19.24 — Wallet Notifications and One Identity Check (December 2026)

**Theme**: The wallet tells people what happened, and bank transfers need one identity check.

### Added
- **Wallet notifications:** a failed send, a finished conversion and a sign-in on a new device (#1378).

### Fixed
- **Bundler-paid sends:** Alchemy estimates the gas limits itself, so its bundler accepts the send (#1377).

### Changed
- **Bank transfers:** Bridge's identity check replaces the Ondato check (#1376).
- **Legal pages:** the Zelta privacy policy lists only the data Zelta keeps (#1375).

---

## Version 7.19.23 — Card Notifications and Paid Sends (December 2026)

**Theme**: Card owners hear about what happens on their card, and Alchemy can pay for sends.

### Added
- **Card payment notifications:** payments, cash withdrawals and refunds (#1372).
- **Card status notifications:** the card is ready, frozen, working again, closed or about to expire, and the card application moved a step (#1373).
- **Bundler-paid sends:** Alchemy's bundler pays for EVM sends under a Gas Sponsorship policy (#1371).

---

## Version 7.19.22 — A Fallback for Sends (December 2026)

**Theme**: EVM sends keep working when one provider fails.

### Added
- **Second send provider:** Alchemy's bundler and Gas Manager next to Pimlico, in either order. The send stays with the provider that sponsored it (#1370).
- **Second read node:** reads turn to a public node when the main node gives no answer (#1370).

---

## Version 7.19.21 — Card PIN and Top-ups in Sight (December 2026)

**Theme**: Card owners can set a card PIN, and a top-up shows while it is on its way.

### Added
- **Set PIN:** the owner chooses a 6-digit card PIN, which goes to the card partner once and is never kept. Off until switched on (#1368).
- **Top-ups in sight:** the wallet names a top-up send after its card, and card activity shows the top-up as pending until the card partner's row arrives (#1369).

---

## Version 7.19.20 — Card Details Shown (December 2026)

**Theme**: The card details page shows the card number.

### Fixed
- **Card details:** the page now frames the card partner's own card page, because Interlace Widget.js on our own page got no card data (#1367).

---

## Version 7.19.19 — One Card Request (December 2026)

**Theme**: A card is requested from the issuer once.

### Fixed
- **One card request:** Lepo takes the issue fee on every request to open a card, even a refused one. A card is now requested once, a refusal stops the top-up at once, and such a card takes no new top-up (#1365).

---

## Version 7.19.18 — Choose Your Card (December 2026)

**Theme**: A user picks which card to get and can hold a second card.

### Delivered Features
- **Card products:** onboarding lists every card on offer, and the user picks one when asking for a card (#1363).
- **Second card:** a user may hold as many cards as the operator allows, and each top-up loads only its own card (#1363).

---

## Version 7.19.17 — Receipts and Conversion History (December 2026)

**Theme**: Receipts that read well, and conversions in the history.

### Delivered Features
- **Receipt:** status and amount first, long transaction ids shortened with a copy button, and a link to the explorer (#1362).
- **Conversion history:** a conversion is one row in the activity list with what was converted and what was received (#1361).

---

## Version 7.19.16 — About This Card (December 2026)

**Theme**: The app says what the card is before it is issued.

### Delivered Features
- **Card product:** one provider-neutral description of the card, served with onboarding (#1360).

---

## Version 7.19.15 — Polymarket USD Conversion (December 2026)

**Theme**: Money paid out as Polymarket USD becomes USDC the app can use.

### Delivered Features
- **Conversion:** the app lists Polymarket USD on the wallet or its key, and one sponsored transaction turns it into USDC (#1359).

---

## Version 7.19.14 — Card Top-ups on Polygon (December 2026)

**Theme**: A reported deposit reaches the card.

### Delivered Features
- **Deposit matching:** a card deposit is matched by the chain it was sent on, so top-ups finish (#1358).

---

## Version 7.19.13 — Security Updates (December 2026)

**Theme**: Patched dependencies and hardening from a review of the smart account work.

### Delivered Features
- **Dependencies:** Filament, the HTML sanitizer and cross-spawn are patched (#1352).
- **Wallet:** only an embedded wallet can own a smart account, and money always goes to the newest smart account (#1354).
- **Cards:** the estimates are rate limited and push text is cleaned (#1355).
- **Payment SDK:** automatic payment is limited to allowed tokens (#1356).

---

## Version 7.19.12 — Card Top-up Minimum (December 2026)

**Theme**: The real top-up minimum shows at once.

### Delivered Features
- **Live minimum:** below the configured floor, the top-up answer names the real minimum, with the first-card fees (#1350).
- **Minimum on open:** the estimate works without an amount, so the app shows the minimum before anything is typed (#1350).

---

## Version 7.19.11 — Smart Account Sends (December 2026)

**Theme**: The first send from a smart account works.

### Delivered Features
- **First send:** the first send from a smart account creates it on chain and uses the current gas price (#1348).
- **Payment SDK limits:** automatic payment in the PHP payment SDK is off by default and needs a ceiling per payment (#1347).

---

## Version 7.19.10 — Smart Accounts and Deposit Alerts (December 2026)

**Theme**: Money on EVM chains lives where the app can send it from, and deposits are seen.

### Delivered Features
- **Smart accounts:** the server keeps each user's money on Polygon, Base, Arbitrum and Ethereum in the smart account their app signer owns. It has one address on all four chains (#1345).
- **Sending:** a send is built from that smart account, and the first send also creates it on chain (#1345).
- **Deposit watching:** registered addresses on these chains are watched, so a deposit shows up in the activity list and as a notification (#1344).
- **Card notifications:** the phone hears when money lands on the card, when a top-up fails, and when a card payment is declined (#1343).

---

## Version 7.19.9 — Card Payments and Name Change (December 2026)

**Theme**: The app hears about every card payment, and people can change their name.

### Delivered Features
- **Card payments in one shape:** the transaction list and Lepo's payment notifications are read the same way. A completed payment no longer shows as unknown (#1339).
- **Payment notifications:** a payment, its fee, a decline or a refund refreshes the card balance and reaches the app at once (#1339).
- **Decline codes:** a declined payment carries a fixed code, so the app can explain it in its own words (#1339).
- **Name change:** `PATCH /api/v1/users/profile` changes the name the app shows (#1338).

---

## Version 7.19.8 — Card Applicants (December 2026)

**Theme**: Card approvals finish without a webhook, and admins see every applicant.

### Delivered Features
- **Approval sync:** the app's poll, a five-minute check and the webhook all finish a Lepo approval (#1333).
- **Second try after a rejection:** a rejection that asks for new documents lets the user send them again (#1333).
- **Card Applicants admin page:** identity check, app step, funding account and card for each applicant (#1333).
- **Admin menu:** single menu items can be hidden on zelta.app (#1335).
- **New zelta.app home page** (#1334).
- **API docs and tests:** l5-swagger 12 (#1332) and five parallel test parts (#1336).

---

## Version 7.19.7 — Wallet Balances (December 2026)

**Theme**: Email-code accounts see their balances on every supported network.

### Delivered Features
- **EVM balances for Privy accounts:** balances and wallet state read the Privy smart-account addresses (#1330).
- **Sign-out stops pushes:** device removal accepts the app's device id (#1330).
- **Faster test runs:** the feature suite runs in four parts (#1329).

---

## Version 7.19.6 — Identity Check Status (December 2026)

**Theme**: The app sees a sent identity check without waiting for the webhook.

### Delivered Features
- **Status read while waiting:** the kyc step reads the status from Lepo at most once every 30 seconds (#1327).
- **Dependency updates:** front-end and HTTP client minor versions (#1323, #1324).

---

## Version 7.19.5 — Card Identity Check (November 2026)

**Theme**: The card identity check works on zelta.app while the SumSub domain allow list is pending.

### Delivered Features
- **Identity-check page switch:** our page or Lepo's hosted page (#1321).
- **Honest return link:** `?status=submitted` only after a submission (#1320).
- **Audit leftovers:** price checks, demo deposit maths, reward schedule (#1319).

---

## Version 7.19.4 — Clean Up (November 2026)

**Theme**: Remove what cannot work, and make every licence exact.

### Delivered Features
- **Dead liquidity endpoints removed:** positions, rewards and impermanent-loss protection (#1314).
- **Exact licence:** the verbatim Apache 2.0 text in the repo and in every package (#1315, #1316).
- **SDK fixes:** real webhook signatures, a working sandbox and the `/v2` base path (#1316).

---

## Version 7.19.3 — Accurate Content (November 2026)

**Theme**: The documentation and the demo site match the code, and the last direct balance writes move onto the ledger.

### Delivered Features
- **Ledger everywhere:** basket, demo and custodian balance changes book through `LedgerPostingService` (#1311).
- **Site and docs audit:** finaegis.org and `docs/` corrected against the code (#1308, #1309).
- **Custodial bridge removed:** `infrastructure/railgun-bridge` is gone (#1310).
- **Dependencies:** safe Composer updates and an npm override (#1307).

---

## Version 7.19.2 — Clearer Availability (November 2026)

**Theme**: Features answer as available only when they can work.

### Delivered Features
- **Card withdrawals need a usable network:** "Send to wallet" is offered once a network has a chain code (#1304).
- **Ondato without credentials:** the start call answers 503 `KYC_PROVIDER_NOT_CONFIGURED` instead of 500 (#1304).
- **Feature states for the app:** `GET /api/v1/mobile/features` answers live, preview or hidden per user (#1306).

---

## Version 7.19.1 — Pilot Card Money, App-Readable SSL Pins (November 2026)

**Theme**: Card top-ups follow the pilot list, and the SSL pins endpoint serves the shape the mobile app reads.

### Delivered Features
- **SSL pins in the app's shape:** per-domain entries with the pins the builds bundle (#1301).
- **Pilot-only top-ups:** one pilot check for cards, top-ups and withdrawals (#1302).
- **Optimized transfer compensation:** the fail step gets its full arguments (#1300).

---

## Version 7.19.0 — One Balance Ledger (November 2026)

**Theme**: Every custodial balance change goes through one posting service on the account's own event stream, the truth the platform was built on.

### Delivered Features
- **LedgerPostingService:** stream events, balance row, history and a unique reference in one transaction; all six former balance writers moved onto it (#1298).
- **Money before records:** transfers, conversions and batch items are completed only after their money moved; projectors only log, so replays move nothing (#1298).
- **Operations:** daily `ledger:verify-balances`, `ledger:align-balances` for old balances, `ledger:in-flight-workflows` for deploys (#1298).

---

## Version 7.18.9 — Android Passkeys from Google Play (November 2026)

**Theme**: The Android app installed from Google Play can sign in with a fingerprint, because the site now lists its signing key.

### Delivered Features
- **Every Android signing key in assetlinks.json:** the Play app signing key and the upload key, from `MOBILE_ANDROID_SHA256_FINGERPRINTS` (#1296).

---

## Version 7.18.8 — Transfer Limits Under Load, Smaller Backups (November 2026)

**Theme**: The transaction limiter holds when transfers arrive at the same moment, the nightly backup reads consistently and skips monitoring rows, and the AI money tools and scheduled batches work.

### Delivered Features
- **Limiter counts before checking:** concurrent transfers can no longer pass the hourly count and amount limits together (#1294).
- **Consistent, smaller backup:** single-transaction dump without Pulse and Telescope rows (#1289).
- **AI ledger tools:** exact amounts and working deposit, withdraw and transfer calls, gated like the REST API (#1291).
- **Scheduled batches and batch page:** scheduled batches start once on time; the detail page works on every database (#1292, #1293).

---

## Version 7.18.7 — Batch Transfers Checked, Files in the Backup (November 2026)

**Theme**: Batch transfers check ownership and move exact money once, and they stay off in production; the nightly backup also holds the stored report files; API keys are counted once and read-only keys cannot change anything.

### Delivered Features
- **Batch transfer ownership and exact amounts:** every item is checked like a single transfer and booked once; `BATCH_PROCESSING_ENABLED` is off by default in production (#1285).
- **Stored files in the nightly backup:** regulatory and reconciliation reports, contracts and public uploads go into the encrypted archive (#1286).
- **API key usage and write checks:** one count per request, write permission on every v2 route that changes something, and the per-transfer limit kept within the daily limit (#1287).

---

## Version 7.18.6 — Backups Off the Server, Limits for API Keys (November 2026)

**Theme**: The nightly database backup leaves the server encrypted, API keys move money only within their owner's limits, and the demo AI endpoints are closed in production.

### Delivered Features
- **Off-server encrypted backups:** a dedicated S3-compatible disk, an archive password, and a deploy check that blocks backups which would stay on the server (#1282).
- **API key money limits:** a per-transfer limit, a daily limit and account pinning, set by the key's owner (#1280).
- **AI endpoints closed in production:** template-only endpoints answer 404, and AI demo mode is off by default (#1279).
- **Dependency advisories cleared:** passkey verification libraries updated (#1283).

---

## Version 7.18.5 — Password Sign-in Off, Money Back From a Card (November 2026)

**Theme**: Password sign-in is off in production without locking out admins, and the code for sending money from a card back to the user's own wallet is in place behind a switch.

### Delivered Features
- **Password sign-in switch:** off by default in production. It comes with an admin sign-in deploy check and an exception for reviewer accounts (#1277).
- **Card withdrawals ("Send to wallet"):** unload, exchange and send with an emailed code, to the user's own wallet only. Off by default (#1276).

---

## Version 7.18.4 — Safer Sign-in, Exact Money and Safe Retries (November 2026)

**Theme**: The gaps a probe of zelta.app showed are closed, account deletion erases as promised, retried money requests cannot move money twice, and every money path books exact amounts.

### Delivered Features
- **Sign-in hardening:** a separate switch for password registration, verified email required on signed-in routes, a per-address limit on login codes, GraphQL introspection off in production and demo routes off in production (#1274).
- **Account deletion:** it erases through one service, with stable blocked-reason codes. An old session cannot reopen a deleted account (#1265).
- **Idempotency:** `Idempotency-Key` deduplication on v2, GCU and bank-transfer POSTs, and the SDKs send one key per POST (#1269).
- **Exact amounts:** decimal maths with asset precision on every money path (#1269, #1272).
- **Projections:** each stored event is applied once, and `event:replay` filters work (#1270).
- **Routes:** a route resolution guard, with broken routes fixed or removed (#1267).
- **Card top-ups:** the path follows the partner's answers, `card_fees` appears in onboarding and the monthly fee is in the Terms. Top-ups stay off (#1273).

---

## Version 7.18.3 — GCU Value on the Demo Site (November 2026)

**Theme**: The demo's GCU basket is valued by value shares, so a small gold weight no longer dominates it, and the composition endpoint works again.

### Delivered Features
- Basket values by value shares with a stored base, rebased when weights change.
- `/api/v2/gcu/composition` reads stored decimal rates as numbers (#1261).

---

## Version 7.18.2 — Top-up Path and Clearer Texts (November 2026)

**Theme**: The top-up pipeline follows the card partner's answers, GCU trades book the price they quote, and the demo site and documentation describe the platform as it is.

### Delivered Features
- The top-up pipeline follows Lepo's answers on fees, loads, conversions, rate limits, balances and deposit matching (#1254). Top-ups stay off.
- GCU buy and sell book the quoted price; fixed demonstration exchange rates for the demo site (#1256).
- Older AI assistant approvals are asked for a spending limit once (#1259).
- The demo site pages and the project documentation are rewritten for v7.18.1 (#1257, #1258).

### Scope Notes
- Top-ups switch on only after one real top-up is tested with the pilot user.

---

## Version 7.18.1 — Card Pilot Fixes (November 2026)

**Theme**: The card partner answered our open questions. The pilot's identity check now starts, and money paths in the ledger book the right amounts.

### Delivered Features
- The identity check gets its SDK token from Lepo's `sumsub-access-token`; an already approved check counts as approved (#1251).
- Asset transfers, wallet conversions and GCU buy and sell move the right amounts, atomically and without double bookings (#1247).
- The MCP consent screen's daily spending limit is saved per approval (#1252).
- Two crashing admin pages fixed and two removed (#1249); zelta.app and admin texts rewritten (#1248, #1250).

### Scope Notes
- The top-up pipeline changes that follow Lepo's answers (fees, loads, conversions, rate limits, balances, deposit matching) are in #1254 for the next release. Top-ups switch on only after that and one real top-up tested with the pilot user. Lepo still has to confirm deposit minimums, confirmations and whether zelta.app needs SumSub allow-listing.
- The GCU quote and fee shown by the trading API still differ from what the conversion books; that needs a product decision.

---

## Version 7.18.0 — Virtual Cards with Lepo Finance (November 2026)

**Theme**: Virtual cards are built for a closed pilot. People in the pilot who pass the identity check will open a card in the Zelta app and see its details on the card partner's secure page. Cards stay off until the pilot is switched on. Adding money from the wallet is built but stays off until Lepo Finance answers the open questions about the money path.

### Delivered Features
- A provider-neutral card layer with Lepo Finance as the first provider (#1219, #1221). Lepo's webhooks are signed and checked, and `ops:verify-env` checks the Lepo settings.
- Card onboarding on the contract agreed with the mobile app: a form description, the `cards.onboarding.updated` event, and our own identity-check page with the SumSub web SDK (#1225, #1230).
- Cards through `/api/v1/cards/issued`, with card numbers shown only on the partner's secure page, card webhooks, and one transaction shape for the app (#1232, #1234, #1235).
- "Add to card": an estimate, top-ups from the wallet, deposit detection and a money pipeline that never repeats Lepo's money calls (#1236, #1237, #1240). It is off through `CARD_TOPUPS_ENABLED=false`.
- 3-D Secure codes in the app, kept encrypted for at most ten minutes (#1236).
- Wallet sends with an unclear network result stay submitted until the chain settles them, and a second concurrent submit gets `409 SUBMIT_IN_PROGRESS` (#1238).
- The larastan 3.15 and phpstan 2.3.7 upgrade, with every new finding fixed or removed (#1233, #1242, #1244). Sign-ins are recorded in `users.last_login_at`, and fraud cases run on the real table.
- Security updates for composer, npm and GitHub Actions (#1222, #1226, #1227, #1229, #1239).
- Legal texts for the card pilot and the operating company, and a legal review of the Zelta terms and privacy policy for EU consumer and data protection law (#1241, #1243).

### Scope Notes
- Top-ups switch on only after Lepo confirms that conversions and card loads are final when they return, how the top-up fee is charged, and whether deposits arrive net of fees. These questions are in the private design document.
- The FinAegis exchange's liquidity add, remove and rebalance flow was removed because it never worked. Asset transfers still fail on a missing `AccountUuid::toString()`, which needs its own decision.

### Required Configuration
- Cards: `CARD_PROVIDERS_ENABLED=lepo`, `LEPO_API_KEY`, `LEPO_WEBHOOK_SECRET`, `LEPO_CARD_TYPE_ID_VIRTUAL`, `LEPO_TIER_ID` and `CARD_PROVIDER_LEPO_PILOT_USERS` while the pilot runs. Lepo must allow the site's domain in its SumSub WebSDK domain list.
- Top-ups: `CARD_TOPUPS_ENABLED`, `CARD_TOPUP_MIN`, `CARD_TOPUP_MAX`, `CARD_TOPUP_TTL_MINUTES` and `LEPO_DEPOSIT_NETWORKS`.
- Legal texts: the `BRAND_LEGAL_*` keys in `.env.zelta.example`.

---

## Versions 7.17.0 and 7.17.1 — Security Releases (November 2026)

These two releases fix the vulnerabilities in advisories GHSA-385w-q6j4-5qw6 (v7.17.0, 19 November) and GHSA-rrfq-93h6-29wj (v7.17.1, 20 November). They cover GraphQL token abilities, card freezes, email changes, password resets, social login, the admin dashboards and account linking for the identity provider's email code. The advisories list the affected components and the upgrade notes.

---

## Version 7.16.0 — Non-Custodial RAILGUN Privacy (Backend) (June 2026)

**Theme**: Migrate the RAILGUN privacy stack to the platform's non-custodial model (the device holds all keys, like Wallet Send). Proving cannot be delegated without surrendering custody, so the device proves on-device and the backend becomes support services. This release is the **backend groundwork** — the user-facing private-transaction flow ships once the mobile on-device engine lands. Also fixes the iOS AASA file that broke passkeys + universal links.

### Delivered Features
- Non-custodial design (`docs/superpowers/specs/2026-06-20-railgun-noncustodial-design.md`) — embedded on-device engine + native Groth16 prover (Railway-style); the legacy server-side custodial bridge + `app.key`-derived seed are retained only until the on-device path ships (Phase 3 teardown).
- `POST /api/v1/privacy/wallet/register` (#1154) — the device registers its **public** `0zk` address; the server holds no seed (`railgun_wallets.encrypted_mnemonic` made nullable). Idempotent per (user, address); 409 cross-user; 422 malformed/unsupported.
- `GET /api/v1/privacy/engine-config` (#1155) — on-device engine bootstrap with SDK-exact shapes (`FallbackProviderJsonConfig`, `NetworkName` incl. bsc → `BNB_Chain`, POI node URLs, `TXIDVersion`) for `startRailgunEngine` + `loadProvider`.
- `POST /api/v1/privacy/rpc/{network}` (#1156) — signed-URL JSON-RPC proxy keeping the provider key server-side: method whitelist (reads + `eth_sendRawTransaction`, batch-aware), per-user limiter, short-lived signed URLs minted by engine-config.
- Phase 0 custody-neutral fixes (#1153) — `ops:verify-env` `privacy.railgun.providers` consistency guard; OpenAPI network enum corrected (`base` → `ethereum/polygon/arbitrum/bsc`); env discoverability docs.
- iOS Apple App Site Association fix (#1152) — the served file had an empty Apple Team ID prefix (`.com.zelta.wallet`), breaking iOS passkeys + the `/pay`/`/verify` universal links; the canonical team id is now the config default.
- Docs — ops runbook `docs/operations/railgun-infra.md` (self-hosted POI node + artifact mirror + key-safe RPC) and rewritten `docs/RAILGUN_MOBILE_INTEGRATION.md`.

### Scope Notes
- **Backend only.** The on-device engine (mobile) is a separate workstream gated on a de-risking spike (embedded Node + native prover + Privy signature-determinism check, which decides the seed model). No user-facing private-transaction claim is made in this release.
- The two adversarial verification passes caught real issues before merge: `artifact_base_url` is inert against the v9 SDK (it hardcodes its IPFS gateway), and the RPC proxy leaked the upstream provider key into logs — both fixed.

### Required Configuration
- For railgun mode: `ZK_PROVIDER=railgun` + `MERKLE_PROVIDER=railgun` + a non-empty `RAILGUN_BRIDGE_SECRET` (now gated by `ops:verify-env`).
- For the on-device engine support services: `RAILGUN_POI_NODE_URLS`, `RAILGUN_ARTIFACT_BASE_URL`, and either `RAILGUN_RPC_UPSTREAM_*` (preferred — proxied, key server-side) or key-safe `RAILGUN_RPC_*`. See `docs/operations/railgun-infra.md`.

---

## Version 7.15.0 — Bridge.xyz Fiat Ramp (June 2026)

**Theme**: Bridge.xyz becomes the primary v1 fiat ↔ stablecoin rail — bank transfers in, USDC on Polygon — with Bridge-hosted KYC, virtual accounts, and the ADR-0006 developer-fee markup mechanism. Converting stablecoins to fiat, where available, will be provided by licensed third parties under their own terms. Plus a landing-page truth-pass and HyperSwitch wired into the real deposit flow.

### Delivered Features
- Bridge.xyz ramp foundations — `bridge_customers` + `ramp_sessions` persistence (`deposit_instructions` encrypted, `source` enum), `KycProviderInterface` adapters under `app/Domain/Compliance/Kyc/`, shared HTTP client + webhook verifier in `app/Infrastructure/Bridge/`. ADR-0005 records why Bridge over Stripe Crypto Onramp; the prior `StripeBridge` scaffolding is soft-renamed to `StripeCryptoOnramp` with a deprecated `RAMP_PROVIDER=stripe_bridge` alias.
- Single webhook endpoint `POST /api/v1/webhooks/bridge` for both KYC (`customer.kyc_link_*`) and ramp (`virtual_account.activity`, `transfer.*`) events — event-level dedupe via `processed_webhook_events (provider='bridge', event_id)`. Verified against Bridge's current asymmetric scheme (`X-Webhook-Signature: t=<unix_ms>,v0=<base64>`, RSA-SHA256 keyed by `BRIDGE_WEBHOOK_PUBLIC_KEY`), legacy HMAC kept as auto-detected fallback (#1115).
- Mobile setup endpoints — `GET /api/v1/user/bridge-setup-status` + `POST /api/v1/user/bridge-kyc-link` with lazy Bridge customer creation (`Idempotency-Key: bridge_customer:{user_id}`). No `require.kyc` middleware: these endpoints *are* the KYC entry point.
- KYC → virtual account flow — auto-VA provisioning on `customer.kyc_link_completed` when the user has a Polygon address; `BlockchainAddressBridgeObserver` retries when the address registers later; VA retry endpoint + push deep-link + quote expiration. WS events `bridge.kyc.completed` / `bridge.kyc.rejected` / `bridge.virtual_account.ready` on `private-user.{userId}` with push fallback on the two KYC terminals.
- Markup mechanism (ADR-0006) — 0.75% Zelta markup on ramp quotes via per-customer `developer_fee_bps` (Free=75, Pro=0), auto-PATCHed by a `SubscriptionTierChanged` listener; operator commands `bridge:sync-dev-fee` (reconciliation, `--all --dry-run` batch mode) and `bridge:inspect-user` (customer + VA + ramp session dump). Ops runbook: `docs/operations/bridge-ramp.md`.
- HyperSwitch wired into the real card-deposit flow (closes #346, PR #1118) — opt-in via `HYPERSWITCH_ENABLED` (off by default; Stripe remains the default rail). Webhook credits via `AccountCreditService`, idempotent through `processed_webhook_events`, deadlock-safe across the tenant connection; credit failures surface as `completion_failed` for operator reconciliation instead of being disguised as completed (#1119).
- Landing truth-pass — copy, SEO meta, schema.org data, and MCP claims aligned with the shipped product (#1112, #1113); README + GitHub presentation accuracy refresh (#1117); redesigned `#get-the-app` section with Android open-testing CTAs; fixed malformed Android install URL, duplicate `/support` footer, and OAuth consent screen SEO/noindex (#1111, #1116, #1114).

### Scope Notes
- v1 is bank-rail **onramp only** — Bridge offramp (`type=off`) throws and lands in v1.1 alongside SWIFT and additional networks (Solana, Base, Arbitrum).
- `users.kyc_status` (Ondato/TrustCert) and `bridge_customers.kyc_status` are partitioned — never conflated.

### Required Configuration
- `BRIDGE_API_KEY`, `BRIDGE_WEBHOOK_PUBLIC_KEY` (current platform credential — set before go-live; the dev passthrough fails closed in production), `RAMP_PROVIDER=bridge`.
- `HYPERSWITCH_ENABLED` stays `false` unless the HyperSwitch rail is being trialled.

---

## Version 7.13.1 — USDT Enablement + Solana Pay QR Spec Fix (May 2026)

**Theme**: Small follow-up to v7.13.0 — surface a stablecoin that was already wired in the token registries but gated by an enum, and bring Solana receive QRs in line with the Solana Pay spec.

### Delivered Features
- USDT is now a first-class send/receive asset alongside USDC. `App\Domain\MobilePayment\Enums\PaymentAsset` gains a `USDT` case (decimals=6, label "Tether USD"). The `WalletQuoteRequest` and `CreatePaymentIntentRequest` validators reference `PaymentAsset::values()` so the enum addition auto-extends every endpoint they protect. `WalletReceiveController`'s previously hard-coded `'in:USDC'` validator is replaced with the same enum reference.
- `EvmTokens::USDT` and `SolanaTokens::KNOWN_MINTS` already carried the USDT contract addresses (polygon `0xc213…58e8f`, arbitrum `0xfd08…fcbb9`, ethereum `0xdac1…31ec7`) and the Solana mint (`Es9v…NYB`) from the v7.12.0 non-custodial Wallet Send work, so the call-encoding and webhook-reconciliation paths needed no change.
- Solana Pay spec compliance — `ReceiveAddressService::buildQrValue` previously emitted `solana:<addr>?spl-token=USDC`, but [solanapay.com/spec](https://docs.solanapay.com/spec) requires the `spl-token` parameter to be the SPL mint address, not the symbol. A new `SolanaTokens::mintFor()` helper resolves the canonical mint per asset (`USDC` → `EPjF…Dt1v`, `USDT` → `Es9v…NYB`). Old QRs were technically spec-noncompliant even for USDC; strict wallets (Phantom, Solflare) now scan correctly.
- `CreatePaymentIntentRequest` validation messages dropped the misleading "Only USDC is supported for v1" / "Only SOLANA and TRON networks are supported for v1" strings (both stale post-v7.12.0 / v7.13.1).

### Operational Follow-Up
- Pimlico's sponsorship policy needs USDT contract addresses added on polygon, arbitrum, and ethereum mainnets, otherwise `pm_sponsorUserOperation` will decline to sponsor USDT transfers. Solana USDT is unaffected (no paymaster on Solana — fees paid in SOL from the user's account). Tracked outside the repo.

---

## Version 7.14.1 — Privy Login Hotfix (May 2026)

**Theme**: A one-bug patch — new users could not sign in on the web.

### Delivered Features
- Privy personal-team provisioning (#1088). Signing in at `/login` with a previously-unused email passed the email-OTP step, then returned a 500 the moment the freshly-created account hit the dashboard. Privy email-OTP signups — web `PrivyWebAuthController` and mobile `POST /api/v1/auth/privy-login` — created the user with a bare `User::create()`, skipping the Jetstream personal-team creation that password signups inherit from `CreateNewUser::createTeam()`. Team features are enabled, so every team-aware Blade view dereferences `Auth::user()->currentTeam`; a team-less user threw `Attempt to read property "name" on null` in `navigation-menu.blade.php`. The new `App\Http\Controllers\Concerns\ProvisionsPersonalTeam` trait provisions the personal team via an idempotent `ensurePersonalTeam()` called on every Privy login — not just signup — so users left team-less by the earlier code path (mobile accounts, and web users whose pre-fix signup 500'd after the row was already inserted) are healed on their next sign-in. Returning-user reproduction tests were added for both transports.

---

## Version 7.14.0 — Wallet Transaction Mirror & Admin Visibility (May 2026)

**Theme**: Close the wallet transaction-history gaps surfaced by a comprehensive architecture review — mirror inbound EVM deposits the way Solana already is, give support a per-user wallet view in the admin panel, make the receipt endpoint serve a real page + PDF, and stop address-poisoning dust from spamming the activity feed.

### Delivered Features
- EVM inbound transaction mirror (#1078). Inbound USDC/USDT deposits on Polygon/Base/Arbitrum/Ethereum were discarded — `ProcessAlchemyWebhookJob` fired a balance broadcast + push, then threw the transaction away, so the deposit never appeared in `GET /api/v1/wallet/transactions` (balance moved, no entry). Solana mirrors every transfer via `HeliusTransactionProcessor`; EVM only tracked outbound sends. The new `EvmTransactionProcessor` persists each transfer to `blockchain_address_transactions` (audit row) and `activity_feed_items` (mobile read model), `firstOrCreate` on the `(tx_hash, chain)` unique index. Amounts resolve from the integer `rawContract.rawValue` to avoid float-precision loss. Outbound sends already owning a feed item via `WalletSendRecordObserver` keep the audit row but skip the duplicate. New `php artisan evm:backfill-transactions` seeds pre-mirror history via the Alchemy `getAssetTransfers` API — the EVM counterpart of `solana:backfill-transactions`.
- Per-user wallet visibility in the admin panel (#1079). Support had no screen for a customer's crypto activity: `/admin/accounts` is the fiat ledger, and no resource surfaced `BlockchainTransaction` / `BlockchainAddress` / `WalletSendRecord`. Three read-only relation managers were added to `UserResource` — Wallet Addresses, Blockchain Transactions (cross-chain, unfiltered — including dust hidden from the customer feed), and Wallet Sends (full lifecycle with `error_code` / `error_message`). Backed by three new `User` relations: `blockchainAddresses` (HasMany), `blockchainTransactions` (HasManyThrough `BlockchainAddress`), `walletSendRecords` (HasMany). On-chain data stays plain-Eloquent — the chain is the system of record, the mirror is a rebuildable projection; event sourcing would duplicate a log we do not own.
- Hosted receipt page + downloadable PDF (#1076). `POST /api/v1/transactions/{txId}/receipt` returned a `sharePayload` link to an unregistered `/receipt/{id}` route (every share link 404'd) and a null `pdfUrl` (no PDF was ever generated). New public `GET /receipt/{shareToken}` renders a branded `noindex` receipt page keyed on an unguessable 64-char token; `ReceiptService` renders the same Blade view to a PDF via dompdf on the public disk, so `pdfUrl` is now a real downloadable file.
- Solana inbound dust filter (#1077). A wallet was hit by address-poisoning spam — six unsolicited 0.00001 SOL transfers, each one becoming an activity-feed entry and a push notification. Inbound native-SOL transfers below `WALLET_SOLANA_DUST_MIN_INBOUND_SOL` (default 0.001 SOL) are now recorded as a `BlockchainTransaction` for audit but kept out of `activity_feed_items`, and `ProcessHeliusWebhookJob` suppresses the push. Token transfers (USDC/USDT) are never filtered.

### Environment
- `WALLET_SOLANA_DUST_MIN_INBOUND_SOL` (default `0.001`) — inbound native-SOL dust threshold. Added to `.env.production.example` and `.env.zelta.example`.
- The EVM backfill command reuses the existing `ALCHEMY_API_KEY`; no new variable.

---

## Version 7.13.2 — Mobile Wallet Bug-Fix Patch (May 2026)

**Theme**: Three small, independent server-side fixes surfaced by mobile Build #8 — Solana send unblocked, receipts work for non-intent transactions, privacy merkle-root gives a clean 4xx/5xx instead of a 500.

### Delivered Features
- Wallet prepare network-casing fix (#1064). `POST /api/v1/wallet/transactions/prepare` previously validated `network` against a hard-coded `'in:solana,polygon,base,arbitrum,ethereum'` rule (lowercase-only), while the quote endpoint used `PaymentNetwork::from($network)` which only accepts the canonical enum values — `SOLANA`/`TRON` uppercase, `polygon`/`base`/`arbitrum`/`ethereum` lowercase. Mobile sending `network: "SOLANA"` (as it does for quote) was rejected on prepare with "selected network is invalid", and the lowercase string `"solana"` wasn't a valid enum case at all. Both endpoints now share `Rule::enum(PaymentNetwork::class)`, so the wire contract is identical and `Rule::enum` is the single source of truth. The downstream `$networkKey = strtolower(...)` normalisation inside `prepareTransaction` is unchanged (internal lowercase-string branching keeps working).
- Receipt endpoint Solana-inbound fallback (#1066). `POST /api/v1/transactions/{txId}/receipt` previously looked up `PaymentIntent::where('public_id', $txId)`, but Solana inbound USDC/USDT lands in `activity_feed_items` + `blockchain_address_transactions` directly via `HeliusTransactionProcessor` — no `PaymentIntent` exists, the lookup returned null, and the controller emitted 422 "Receipt can only be generated for confirmed transactions" even though the activity feed reported the same transaction as `confirmed`. `ReceiptService::generateReceipt` now resolves the `ActivityFeedItem` first (matching the unified ID mobile already gets back from `GET /wallet/transactions` and `GET /transactions/{id}`), then either pulls merchant + fee details from the linked `PaymentIntent` via `reference_type`/`reference_id` (preserving merchant-payment behaviour) or builds the receipt from the activity row + Helius `metadata.tx_hash` / `metadata.fee_usd` when no intent exists. `payment_intent_id` was already nullable in the schema; non-intent receipts use `(user_id, tx_hash)` for idempotency.
- Privacy merkle-root 503 guard (#1065). `GET /api/v1/privacy/merkle-root?network=…` or `?chain_id=…` previously emitted an uncaught `RuntimeException` from `MerkleTreeService::fetchMerkleRootFromChain` (thrown by the production binding's "not implemented" path) as a generic HTTP 500. The controller now catches `RuntimeException` and returns `HTTP 503 { error: { code: "ERR_PRIVACY_310", message: "Privacy pool is not available on this deployment." } }`, giving mobile's shield-feature gating a stable code to branch on. The service layer is unchanged — `RuntimeException` remains the correct "not configured" signal from the provider; only the controller translation is new.

### CLAUDE.md
- Wallet Send pitfall table gains a "Network casing on quote vs prepare" row pinning the contract: both endpoints validate against `PaymentNetwork::values()` (case-sensitive); response is `{ success, data: { quote_id, network, ... } }` (snake_case keys inside `data`); request bodies on prepare/submit are camelCase (`quoteId`, `intentId`). Future asset/network additions inherit this convention automatically.

---

## Version 7.13.0 — Plan B Subscriptions / In-App Purchases (May 2026)

**Theme**: Mobile-driven IAP subscriptions (Apple App Store + Google Play) with a hardened revenue path — webhook-replay-safe ingestion, trial-card-fingerprint anti-abuse, GDPR consent log, and ERR_SUB_002 mobile-error contract.

### Delivered Features
- `POST /api/v1/subscriptions/iap/verify` — exchange an Apple StoreKit 2 JWS or Google Play subscription token for a Zelta subscription record. Persists `subscriptions` + `iap_subscriptions` rows, idempotent via `(provider, original_transaction_id)` unique index. Family-Sharing / stale-receipt / cross-account collisions surface as HTTP 409 with the mobile-aligned `ERR_SUB_002 { kind, attemptedSource, existingSubscription: { source, currentPeriodEndsAt } }` envelope.
- Apple JWS verification — fail-closed stub at slice merge time, replaced with real Apple Root CA G3 cert-pinned chain validation + ES256 signature check in a follow-up (no new vendor deps; PHP `openssl_*` built-ins only). Staging-only bypass: `APPLE_JWS_VERIFICATION_BYPASS=true` (rejected in production).
- Google Play Real-Time Developer Notifications (RTDN) — Cloud Pub/Sub push subscription delivers subscription state transitions; `ProcessedWebhookEvent` table backs idempotent ingestion (`provider`, `event_id` unique).
- Apple App Store Server Notifications V2 — same idempotent ingestion path; subscriptions reconciled against the latest signed payload.
- Revenue outbox + event ledger — `revenue_outbox_events` queues downstream side-effects (cue grants, analytics), `revenue_events` is the append-only ledger that survives reconciliation reruns.
- Trial-card-fingerprint anti-abuse — `trial_card_fingerprints` records the (provider, hashed-PAN-or-equivalent) tuple on first paid intent; subsequent free-trial attempts from the same fingerprint are rejected before they reach the store.
- GDPR consent log — `subscription_consent_log` captures the user's affirmative consent for recurring billing + the consent-version string at purchase time. Mobile passes the consent payload through the verify endpoint.
- IAP receipt pseudonymisation — `IapReceiptPseudonymiser` HMACs raw receipts with `IAP_RECEIPT_PEPPER` before logging or persisting. Pepper is one-way; rotation is a manual operator runbook.
- Web `/login` Privy email-OTP `Origin` header — `PrivyEmailOtpClient` now sends `Origin: <web origin>` (config: `privy.web_origin`, env: `PRIVY_WEB_ORIGIN`, falls back to `app.url`) so Privy's REST allowlist accepts server-to-server `/passwordless/{init,authenticate}` requests. Mobile JWT path is unaffected.
- Device-takeover guard returns HTTP 409 with a structured error code instead of a generic 500. `DeviceTakeoverAttemptException` had declared `getHttpStatusCode(): int { return 409; }` since the v2.2.0 security hardening (#348) but had no `render()` and no `HttpException` parent, so the guard fell through to Laravel's default handler. `POST /api/v1/notifications/register-device` now returns `{message, error: "DEVICE_REGISTERED_TO_DIFFERENT_USER"}` with status 409. Filed issue #1059 to revisit whether the guard should be scoped to credential-bound devices only (biometric or passkey enabled), since push-only rows have no credential material to defend.

### Mobile Error Contract (ERR_SUB_002)
Plan B v1.3.0 settled on a single ERR_SUB_002 envelope for all IAP conflict states; mobile branches on `conflict.kind`:

```jsonc
HTTP 409 {
  "error": {
    "code": "ERR_SUB_002",
    "conflict": {
      "kind": "two_stores_active" | "different_zelta_user" | "family_sharing_unsupported" | "stale_receipt",
      "attemptedSource": "apple" | "google",
      "existingSubscription": { "source": "apple" | "google", "currentPeriodEndsAt": "<ISO 8601>" }
    }
  }
}
```

`existingSubscription` is always populated — for stale-receipt / family-sharing cases the receipt-reported source + expiry are used. The earlier `ERR_SUB_008` / `ERR_SUB_009` codes were dropped (mobile never branched on them).

### Required Configuration
- `IAP_RECEIPT_PEPPER` — 64-hex-char HMAC pepper. Generate with `openssl rand -hex 32`. **Never rotate** without the manual runbook — pre-rotation receipts become unrecoverable.
- `GITLEAKS_LICENSE` — gitleaks-action v2+ org license, required on every PR's Security Scan workflow. Set under **both** Actions secrets and Dependabot secrets scopes.
- `APPLE_PRODUCT_MONTHLY_PRO` / `APPLE_PRODUCT_ANNUAL_PRO` — App Store Connect product identifiers. Block on Apple Developer enrollment.
- `GOOGLE_PLAY_SERVICE_ACCOUNT_PATH` or `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON` — Play Console service account JSON for entitlement verification.
- Pub/Sub topic `projects/<project-id>/topics/zelta-play-rtdn` + Financial-data role grant in Play Console.
- `PRIVY_WEB_ORIGIN=https://<web-host>` — only needed when web `/login` lives on a different host than `APP_URL`. The host must also be added to Privy dashboard → Settings → Allowed origins.

### Operator Runbook
- Pre-flight: confirm `IAP_RECEIPT_PEPPER` is set in production env (hard-throws on first verify otherwise), `GITLEAKS_LICENSE` is in both secret scopes, Pub/Sub topic + Financial-data role are granted, Privy dashboard allowlist contains the production web origin.
- Post-deploy smoke test for Privy web `/login`: `sudo -u www-data php artisan tinker --execute="app(App\Domain\Auth\Services\PrivyEmailOtpClient::class)->sendCode('you+test@example.com');"` — expect no exception.
- Apple IAP gate: Apple Developer enrollment + ASC product config must complete before Apple verify path is exercised. Until then, the JWS verifier fails closed (rejects all Apple receipts).

---

## Version 7.12.0 — Non-Custodial Wallet Send (May 2026)

**Theme**: Replace server-side signing with Privy embedded wallets — passkey-controlled smart accounts on EVM, device-bound ed25519 on Solana, device signs every transaction.

### Delivered Features
- `POST /api/v1/auth/privy-login` exchanges a Privy JWT (verified via JWKS with `iss`/`aud`/`exp` checks) for a Sanctum token; auto-creates the user on first login
- `POST /api/v1/wallet/addresses` registers Privy-derived addresses — EVM smart-account address mirrored across polygon/base/arbitrum/ethereum, plus one Solana ed25519 row in `blockchain_addresses` so existing webhook sync, balance lookups, and tx indexers continue to work unchanged
- `POST /api/v1/wallet/transactions/prepare` returns an unsigned payload (Solana legacy tx message bytes; EVM ERC-4337 v0.6 UserOperation with Pimlico paymaster sponsorship), persists a `wallet_send_records` row in `pending` state, honors the `Idempotency-Key` HTTP header
- `POST /api/v1/wallet/transactions/submit` accepts the device-signed payload and broadcasts via Helius (Solana) or Pimlico bundler (EVM)
- Confirmation tracking: `HeliusTransactionProcessor` flips Solana records to `confirmed` from the existing webhook; `PollEvmWalletSendConfirmations` polls the bundler for in-flight EVM UserOps
- Wire contract is camelCase end-to-end (`quoteId`, `intentId`, `evm.ownerPasskeyCredentialId`) to match mobile RN/TS request types
- Operator commands: `php artisan privy:verify-jwt <token>` (verify a Privy JWT against the live issuer and dump claims), `php artisan wallet:inspect-user <email>` (Privy linkage + addresses + recent send records, read-only)

### Stripped Surface (hard cutover, project not yet live)
- `POST /api/v1/auth/sign-userop` — custodial UserOp signing
- `POST /api/v1/wallet/transactions/send` — custodial dispatch
- All `/api/v1/wallet/recovery-shard-backup/*` endpoints — Shamir-based recovery shards no longer needed under Privy

### Required Configuration
- `PRIVY_APP_ID`, `PRIVY_APP_SECRET`, `PRIVY_JWKS_URL` in production env
- `php artisan migrate` adds `users.privy_user_id` (unique nullable) and `users.privy_linked_at`

---

## Future / Unscheduled

Items below are designed but not yet scheduled. They await demand signals (typically a second partner asking for the same capability) before engineering commits.

### MPP Wholesale / Aggregator Model

**Spec:** [`docs/superpowers/specs/2026-04-18-mpp-wholesale-aggregator-model.md`](superpowers/specs/2026-04-18-mpp-wholesale-aggregator-model.md)
**Trigger:** Second commercial partner asks for wholesale API access

Lets partners consume Zelta APIs wholesale and resell under their own billing relationship. Partner gets one API key + negotiated per-unit pricing; their customers never see Zelta branding or create Zelta accounts. ~80% of infrastructure already exists in `FinancialInstitutionPartner`; estimated 1-2 weeks engineering when prioritized.

### MPP White-Label Embed Model

**Spec:** [`docs/superpowers/specs/2026-04-18-mpp-whitelabel-embed-model.md`](superpowers/specs/2026-04-18-mpp-whitelabel-embed-model.md)
**Trigger:** Multiple partners ask for branded end-user checkouts, OR a strategic platform partnership requires white-label

Embeddable JS widget that renders Zelta's 402 payment flow inside the partner's own UI with their branding. Partner's end users get multi-rail payments (USDC/Stripe/Lightning) without leaving the partner's site. Requires publishable keys, widget engineering, CDN infrastructure. Estimated 4-6 weeks engineering.

---

*Document Version: 7.19.24*
*Updated: December 4, 2026 (v7.19.24 wallet notifications and one identity check)*
