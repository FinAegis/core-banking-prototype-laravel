# Early Release History

This file is a historical record of the early development phases. It used an older numbering, so its version numbers do not match the current release line. For example, the "8.0.0" entry below is older than every release of the current v7 line. Some of its dates are also unreliable. The repository history starts in August 2024, and the migration named in the 0.1.0 entry is dated June 2025.

The latest release is v7.19.2 (2026-11-29). Current release notes are kept in [CHANGELOG.md](../../CHANGELOG.md), and this file is no longer updated.

> FinAegis is open-source software. Using it does not make a deployment compliant. Licensing and regulatory compliance are the responsibility of the operator of each deployment. Nothing here is legal advice.
>
> Many of the modules below run only in demo mode at v7.19.2. The exchange and liquidity pools need `TRADING_ENABLED`, and the Basket, Governance, Lending, Stablecoin and Treasury modules are disabled on the production site. See [FEATURES.md](FEATURES.md) for where each feature runs.

> The Global Currency Unit (GCU) is a software demonstration — a reference implementation built with FinAegis. It is not issued, offered or sold to anyone and has no monetary value. Any GCU balances, conversions or basket "votes" shown in the demo are simulated. Offering to the public in the EU a token that references a basket of currencies and/or commodities would require authorisation as an asset-referenced token issuer under MiCA (Title III); no such authorisation is held.

*Named third-party providers below: Integration adapters for third-party APIs; no partnership or endorsement implied.*

## [8.0.0] - 2024-09-07 - Phase 8 Advanced Trading & DeFi Features

### Added
- **Exchange Engine**: Full trading platform with order book management
  - Event-sourced architecture with OrderAggregate
  - Saga-based matching engine for reliable execution
  - Support for market and limit orders with partial fills
  - Maker/taker fee model implementation
- **Liquidity Pools**: Automated Market Maker (AMM) implementation
  - Constant product formula for price discovery
  - Liquidity provider tokens for tracking shares
  - Dynamic fee distribution to LPs
  - Multi-asset pool support
  - *Note (v7.18.1): the flow for adding, removing and rebalancing liquidity was removed in v7.18.0 because it never worked. Pool lists, swaps, positions, rewards and impermanent-loss protection remain. Pools have two assets only.*
- **Stablecoin Framework**: Collateralized stablecoin minting/burning module
  - Multi-collateral support (ETH, BTC, other assets)
  - Health factor monitoring with real-time valuation
  - Automated liquidation at configurable thresholds
  - Oracle price aggregation for accurate valuations
- **Blockchain Wallet System**: Multi-chain wallet support
  - Bitcoin (Native SegWit), Ethereum (ERC-20)
  - Polygon Layer 2, Binance Smart Chain
  - HD Wallet Generation (BIP44-compliant)
  - Secure key storage with encryption
- **P2P Lending Module**: Peer-to-peer lending marketplace workflows
  - Credit scoring using multiple data sources
  - Risk assessment and categorization
  - Automated repayment processing
  - Collateralized and uncollateralized loans
- **External Exchange Integration**: 
  - Binance, Kraken, and Coinbase connectors
  - *Note (v7.18.1): only the Binance and Kraken exchange connectors exist in the code today.*
  - Unified interface for all exchanges
  - Arbitrage opportunity detection

### Changed
- **Architecture**: Enhanced to support DeFi and trading features
- **API**: Expanded with Phase 8 endpoints for all new features
- **Performance**: Optimized for high-frequency trading operations

### Technical Details
- Comprehensive test coverage for all Phase 8 features
- Full API documentation with OpenAPI specifications

## [7.0.0] - 2024-09-07 - GCU Demo Governance and Trading Modules

### Added
- **GCU Voting System**: Simulated voting implementation for the GCU demo
  - Monthly voting templates for currency basket composition
  - Vue.js interactive voting dashboard
  - Asset-weighted voting (simulated demo votes)
  - Automated basket rebalancing based on vote results
- **Enhanced Security Features**: 
  - Two-factor authentication (2FA) implementation
  - OAuth2 social login integration
  - Complete password reset flow
  - Email verification system
- **GCU Trading Operations**:
  - Simulated conversions for the GCU demo
  - Order management system
  - Trading history and transaction tracking
  - Real-time price updates
- **Subscriber Management**: 
  - Comprehensive newsletter system
  - Marketing campaign management
  - Subscriber analytics dashboard
- **Browser Testing**: Critical path test coverage
- **Navigation Improvements**: 
  - Menu reorganization for better UX
  - Enhanced mobile responsiveness

### Changed
- **Test Coverage**: Increased from 50% to 88%
- **API Performance**: Optimized to maintain <100ms response times
- **Navigation Structure**: Reorganized authenticated area menus

### Fixed
- **Navigation Routes**: Fixed multiple route errors and 404s
- **Stablecoin Integration**: Fixed integration test failures
- **Dashboard SQL Errors**: Resolved balance display issues
- **Transaction Counting**: Fixed dashboard transaction count errors

## [6.2.0] - 2024-06-22 - Enhanced UI & Complete API Documentation

### Added
- **Missing Wallet Views**: Created all missing wallet interface pages
  - Deposit funds page with bank transfer and card options
  - Withdraw funds page with bank selection
  - Transfer money page for internal transfers
  - Convert currency page with real-time exchange rate preview
- **Improved Navigation**: Restructured navigation menu for better usability
  - Direct links to important features (Dashboard, Transactions, Banks, Voting)
  - Quick Actions dropdown for transactional operations
  - Icons added to quick actions for visual clarity
- **Complete API Documentation**: Added OpenAPI annotations to all controllers
  - Authentication endpoints fully documented (register, login, logout, refresh)
  - All API endpoints now have complete documentation
  - API documentation available at `/api/documentation`

### Changed
- **Navigation Menu**: Reorganized from single dropdown to multiple direct links
- **Voting Page**: Converted from Vue.js to server-side rendering for simplicity
- **API Documentation**: Fixed duplicate @OA\Info annotations

### Fixed
- **Registration Form**: Fixed "is_business_customer field is required" error
- **Missing Views**: All wallet routes now have corresponding view files
- **API Documentation**: All controllers now have proper OpenAPI annotations

## [6.1.0] - 2024-06-22 - Load Testing & Security Audit Preparation

### Added
- **Load Testing Framework**: Comprehensive performance testing suite
  - RunLoadTests command for isolated performance testing
  - Performance benchmarking and comparison tools
  - GitHub Action for automated performance regression testing
  - Detailed performance optimization documentation
- **Security Audit Preparation**: A security checklist, an OWASP Top 10 test suite and security headers middleware
  - Comprehensive security audit checklist
  - Security testing suite covering OWASP Top 10
  - Security headers middleware for enhanced protection
  - Incident response and monitoring documentation
- **User Documentation**: Complete user and developer guides
  - Getting Started guide for new users
  - Comprehensive GCU User Guide
  - API Integration Guide for developers
  - Performance optimization best practices
- **Authentication Features Documentation**: Enhanced documentation for existing auth features
  - User registration with email verification
  - JWT/Sanctum token authentication
  - Two-factor authentication (2FA) support
  - Password reset functionality
  - Role-based access control (RBAC)
  - API authentication endpoints documentation

### Changed
- **CI/CD**: Updated GitHub Actions to v4 for better performance
- **Testing**: Fixed UserVotingControllerTest with GCU balance requirements
- **Documentation**: Updated FEATURES.md to include comprehensive authentication details

## [6.0.0] - 2024-06-21 - GCU Demo UI

### Added
- **GCU User Interface**: Demo user experience for the Global Currency Unit (GCU) reference implementation
  - GCU wallet dashboard with simulated balance display
  - Interactive bank allocation interface with visual sliders (demo)
  - Simulated voting dashboard for monthly basket composition
  - Enhanced transaction history with multi-asset support
- **Public API v2**: External developer API with webhook support
  - PublicApiController with API info and status endpoints
  - WebhookController for real-time event notifications
  - GCUController with GCU-specific endpoints
  - Comprehensive SDK documentation and examples
- **Webhook System**: Queued delivery with retries and signatures
  - Full webhook CRUD operations
  - Delivery tracking with retry logic
  - Signature verification for security
  - Event-driven architecture integration
- **Third-party Integrations**: Developer tools and resources
  - Postman collection for API testing
  - SDK guides for multiple programming languages
  - API integration examples
  - Production best practices documentation

### Changed
- **Transaction UI**: Enhanced with real-time filtering and summary cards
- **API Architecture**: Expanded to support external integrations

## [5.2.0] - 2024-06-21 - Transaction Processing & Resilience

### Added
- **Performance Optimization**: Sub-second transfer processing with intelligent caching
- **Resilience Patterns**: 
  - Circuit breaker service for preventing cascade failures
  - Retry service with exponential backoff
  - Fallback service for graceful degradation
- **Transaction Projections**: Dedicated projection system for optimized transaction queries
- **Daily Reconciliation**: Automated balance reconciliation across all custodians
- **Bank Health Monitoring**: Real-time monitoring with automated alerting
- **GDPR Tooling**: Full GDPR controller with data export and deletion
- **KYC Management**: Complete KYC workflow with document management

### Changed
- **Transfer Performance**: Optimized from 200ms to 50ms average processing time
- **Error Handling**: Enhanced with resilience patterns across all bank operations

## [5.1.0] - 2024-06-20 - Bank Connector Adapters

### Added
- **Bank Connectors**: Connector adapters for the Paysera, Deutsche Bank and Santander APIs (integration adapters for third-party APIs; no partnership or endorsement implied)
- **Multi-Bank Transfers**: Routing logic across bank connector adapters
- **Settlement Processing**: Inter-bank settlement workflow modules
- **Custodian Webhooks**: Real-time webhook processing for bank events
- **Balance Synchronization**: Automated synchronization with external custodians

## [4.3.0] - 2024-06-19 - Compliance Framework

### Added
- **KYC/AML System**: Complete Know Your Customer implementation
- **Regulatory Reporting**: CTR and SAR report generation
- **GDPR Tooling**: Data protection and privacy management
- **Audit Logging**: Comprehensive audit trail for all operations
- **Compliance Monitoring**: Real-time suspicious activity detection

## [4.2.0] - 2024-06-18 - Enhanced Governance & GCU

### Added
- **GCU demo**: reference implementation of a basket-referenced unit with simulated governance
- **User Voting Interface**: Intuitive voting system for basket composition
- **Bank Preferences**: User-specific bank allocation preferences (demo)
- **Weighted Voting**: Asset-weighted voting power calculations
- **Monthly Polls**: Automated monthly voting poll creation

### Changed
- **Governance System**: Enhanced with GCU-specific voting templates
- **Basket Management**: Added support for user-driven rebalancing

## [4.1.0] - 2024-06-17 - Basket Assets

### Added
- **Basket Asset System**: Composite assets with fixed/dynamic rebalancing
- **Basket Services**: Value calculation and rebalancing services
- **Basket API**: Complete REST API for basket operations
- **Decomposition/Composition**: Convert between baskets and components
- **Performance Tracking**: Historical basket performance analytics

## [4.0.0] - 2024-06-16 - Governance System

### Added
- **Democratic Governance**: Poll and vote system for platform decisions
- **Voting Strategies**: Multiple voting power calculation strategies
- **Governance Workflows**: Automated execution of governance decisions
- **Admin Interface**: Complete poll and vote management

## [3.0.0] - 2024-06-15 - Platform Integration

### Added
- **Admin Dashboard**: Comprehensive Filament v3 administration interface
- **REST APIs**: Complete API coverage with OpenAPI documentation
- **Transaction History**: Enhanced with asset and exchange rate support
- **Export Functionality**: Export data to CSV/XLSX formats
- **Real-time Widgets**: Dashboard widgets for system monitoring

## [2.0.0] - 2024-06-15 - Exchange Rates

### Added
- **Exchange Rate System**: Multi-provider rate management
- **Rate Providers**: ECB, Fixer, and mock providers
- **Currency Conversion**: Real-time conversion APIs
- **Multi-Asset Transactions**: Full support for non-USD transactions
- **Rate Caching**: Performance optimization for rate queries

## [1.0.0] - 2024-06-15 - Multi-Asset Foundation

### Added
- **Multi-Asset Support**: Core infrastructure for multiple currencies
- **Asset Management**: Asset model with precision handling
- **Account Balances**: Multi-asset balance tracking per account
- **Backward Compatibility**: Maintained compatibility with USD-only operations
- **Event Sourcing**: Multi-asset aware events and aggregates

## [0.1.0] - 2024-06-14

### Added
- **Database Schema Enhancement**: Added `debit` and `credit` fields to `turnovers` table for proper accounting
- **Comprehensive Error Logging**: Implemented detailed error logging for transaction hash validation failures
- **Advanced Account Validation**: Enhanced `AccountValidationActivity` with fuller validation logic:
  - KYC document verification with field validation and email format checking
  - Address verification with domain validation and temporary email detection  
  - Identity verification with name validation, email uniqueness checks, and fraud detection
  - Compliance screening with sanctions list matching, domain risk assessment, and transaction pattern analysis
- **Enhanced Batch Processing**: Upgraded `BatchProcessingActivity` with realistic banking operations:
  - Daily turnover calculation with proper debit/credit accounting
  - Account statement generation with transaction history and balance calculations
  - Interest processing with daily compounding for savings accounts
  - Compliance monitoring with suspicious activity detection and regulatory flagging
  - Regulatory reporting including CTR, SAR candidates, and monthly summaries
  - Archive management for transaction data retention
- **Test Coverage**: Added comprehensive test suites for new validation and batch processing functionality
- **Documentation**: Updated CLAUDE.md with implementation details and architectural improvements

### Changed
- **Turnover Model**: Enhanced to support separate debit and credit fields while maintaining backward compatibility
- **TurnoverFactory**: Updated to generate realistic test data with proper debit/credit relationships
- **TurnoverRepository**: Modified to update both legacy `amount` field and new `debit`/`credit` fields
- **TurnoverCacheService**: Adapted to work with new schema while maintaining API compatibility

### Fixed
- **Schema Mismatch**: Resolved test failures in `TurnoverCacheTest` by implementing proper debit/credit schema
- **UUID Type Casting**: Fixed type casting issues in cache service tests
- **Placeholder Implementations**: Replaced all placeholder code with full implementations

### Technical Details
- **Migration**: `2025_06_14_120541_add_debit_credit_fields_to_turnovers_table.php`
- **Files Modified**:
  - `app/Models/Turnover.php` - Added new fillable fields
  - `app/Domain/Account/Repositories/TurnoverRepository.php` - Enhanced with debit/credit logic
  - `app/Domain/Account/Workflows/AccountValidationActivity.php` - Comprehensive validation implementation
  - `app/Domain/Account/Workflows/BatchProcessingActivity.php` - Enhanced batch operations
  - `app/Console/Commands/VerifyTransactionHashes.php` - Added error logging
  - `database/factories/TurnoverFactory.php` - Updated for new schema
  - `tests/Feature/Cache/TurnoverCacheTest.php` - Re-enabled and fixed
- **Files Added**:
  - `tests/Domain/Account/Workflows/AccountValidationActivityTest.php` - New test suite
  - `tests/Domain/Account/Workflows/BatchProcessingActivityTest.php` - New test suite

### Security
- **Enhanced Logging**: Added comprehensive error context for hash validation failures
- **Compliance Monitoring**: Implemented automated detection of suspicious patterns and regulatory compliance checks
- **Audit Trails**: Enhanced audit logging for validation and batch processing operations

### Performance
- **Cache Compatibility**: Maintained existing cache performance while adding new schema support
- **Batch Processing**: Optimized batch operations for large-scale daily processing

---

## Previous Releases

See git history for previous changes and releases.