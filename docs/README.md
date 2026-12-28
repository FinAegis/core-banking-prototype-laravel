# FinAegis Documentation

> FinAegis is open-source software. Using it does not make a deployment compliant. Licensing and regulatory compliance are the responsibility of the operator of each deployment. Nothing here is legal advice.
>
> Some documents in this repository describe concepts, plans or demo features; none of them describe a licensed service.

This is the documentation for FinAegis, an open-source reference platform for core banking software. It covers the 62 domain modules, the APIs and how to run the platform. The current release is v7.20.9.

## Start here

| If you want to... | Start with... |
|-------------------|---------------|
| **Try the platform** | [Getting Started](05-USER-GUIDES/GETTING-STARTED.md) |
| **Set up development** | [Development Guide](06-DEVELOPMENT/DEVELOPMENT.md) |
| **Integrate through the API** | [REST API Reference](04-API/REST_API_REFERENCE.md) |
| **Understand the architecture** | [Architecture Overview](02-ARCHITECTURE/ARCHITECTURE.md) |
| **Build AI agents** | [AI Framework](13-AI-FRAMEWORK/README.md) |
| **Run a deployment** | [Deployment Guide](10-OPERATIONS/DEPLOYMENT_GUIDE.md) and the [runbooks](#runbooks) |
| **See what changed** | [Changelog](../CHANGELOG.md) and [Version Roadmap](VERSION_ROADMAP.md) |

## Documentation by topic

### Vision and strategy
- [GCU Vision](01-VISION/GCU_VISION.md) describes the GCU demo concept. GCU is a software demonstration that is not issued or offered.
- [Platform Vision](01-VISION/UNIFIED_PLATFORM_VISION.md) describes the overall platform.
- [Roadmap](01-VISION/ROADMAP.md) lists the development phases.

### Architecture
- [System Architecture](02-ARCHITECTURE/ARCHITECTURE.md) gives the technical overview.
- [Architectural Roadmap](ARCHITECTURAL_ROADMAP.md) assesses the current architecture and lists the next steps.
- [Workflow Patterns](02-ARCHITECTURE/WORKFLOW_PATTERNS.md) explains sagas and orchestration.
- [Domain Dependencies](02-ARCHITECTURE/DOMAIN_DEPENDENCIES.md) shows which domain modules depend on which.
- The v2.0.0 [multi-tenancy plan](archive/V2.0.0_MULTI_TENANCY_ARCHITECTURE.md) is archived. It still explains how team-based tenant isolation was designed.

### Security
- [Threat Model](THREAT_MODEL.md) lists the security threats and how they are handled.
- [Security Audit Scope](SECURITY_AUDIT_SCOPE.md) describes what an external security audit should cover.
- [Account flags](security/account-flags.md) lists the per-account bypass flags and the code that reads each one.
- [Regulatory claims audit](REGULATORY-CLAIMS.md) records every claim that was corrected or withdrawn, and the disclaimers the project uses.

### Features
- [Feature Overview](03-FEATURES/FEATURES.md) lists the features.
- [Exchange Trading](03-FEATURES/EXCHANGE.md) describes the demo trading engine.
- [Treasury Management](03-FEATURES/TREASURY-MANAGEMENT.md) describes cash-allocation modelling.
- [Liquidity Pools](03-FEATURES/LIQUIDITY-POOLS.md) describes pools and swaps in the demo trading engine.
- [Demo Mode](03-FEATURES/DEMO-MODE.md) describes the demo environment.

### API reference
- [REST API](04-API/REST_API_REFERENCE.md) documents the REST endpoints. A running deployment also serves the OpenAPI documentation at `/api/documentation`.
- The GraphQL API is served at `/graphql`. [`graphql/schema.graphql`](../graphql/schema.graphql) imports 43 domain schemas plus `directives` and `subscriptions`.
- [WebSocket Streaming](04-API/REST_API_REFERENCE.md#websocket-streaming) describes the real-time events.
- [BIAN API](04-API/BIAN_API_DOCUMENTATION.md) describes the endpoints modelled on the BIAN banking standard.
- [Webhook Integration](04-API/WEBHOOK_INTEGRATION.md) explains event notifications.
- [CQRS Implementation](04-API/CQRS_IMPLEMENTATION.md) explains how commands and queries are separated.

### Payment protocols
- [Multi-protocol payments](MULTI_PROTOCOL_PAYMENTS.md) explains how x402, the Machine Payments Protocol and AP2 work together.
- [Machine Payments Protocol](MACHINE_PAYMENTS_PROTOCOL.md) describes the MPP endpoints and settings.
- [AP2 mandates](AP2_MANDATES.md) describes agent payment mandates.
- The [x402 protocol reference](04-API/x402-protocol-reference.md) describes the x402 payment protocol itself.

### Mobile app backend
- [Mobile API Compatibility](MOBILE_API_COMPATIBILITY.md) lists the endpoints the Zelta mobile app uses.
- [FinCard Mobile Integration](FINCARD_MOBILE_INTEGRATION.md) describes the FinCard card endpoints. FinCard is not switched on.
- The [Ondato mobile guide](ondato/mobile-integration-guide.md) explains how the app runs the Ondato identity check.
- [RAILGUN Mobile Integration](RAILGUN_MOBILE_INTEGRATION.md) describes the support services for the on-device RAILGUN privacy engine.

### User guides
- [Getting Started](05-USER-GUIDES/GETTING-STARTED.md) covers the first steps.
- [Demo Guide](05-USER-GUIDES/DEMO-USER-GUIDE.md) walks through the demo environment.
- [Wallet Management](05-USER-GUIDES/WALLET_MANAGEMENT_GUIDE.md) explains how to manage wallets.
- [Exchange Trading](05-USER-GUIDES/EXCHANGE_ENGINE_GUIDE.md) explains the demo trading engine.
- The peer-to-peer lending and stablecoin guides were withdrawn and deleted. [REGULATORY-CLAIMS.md](REGULATORY-CLAIMS.md) explains why.
- [GCU demo guide](05-USER-GUIDES/GCU-USER-GUIDE.md) explains the Global Currency Unit software demonstration. It is simulated and is not issued, offered or sold.

### Development
- [Development Setup](06-DEVELOPMENT/DEVELOPMENT.md) explains how to set up the environment.
- [Testing Guide](06-DEVELOPMENT/TESTING_GUIDE.md) explains the test patterns and tools.
- [Demo Environment](06-DEVELOPMENT/DEMO-ENVIRONMENT.md) explains how demo mode works for developers.

### Partners
- The [Partner Integration Guide](PARTNER_INTEGRATION_GUIDE.md) explains how a partner connects to the platform.
- The [Partner Onboarding Checklist](PARTNER_ONBOARDING_CHECKLIST.md) lists the steps to go live as a partner.

### Developer resources
- [API Integration Guide](09-DEVELOPER/API-INTEGRATION-GUIDE.md) explains integration patterns.
- [SDK Guide](09-DEVELOPER/SDK-GUIDE.md) explains the JavaScript, PHP and Python SDKs.
- [API Examples](09-DEVELOPER/API-EXAMPLES.md) has code examples.
- [Building basket currencies](tutorials/BUILDING_BASKET_CURRENCIES.md) is a tutorial for the basket API.
- The [Postman Collection](../public/postman/Zelta-API.postman_collection.json) is generated from the OpenAPI specification. [09-DEVELOPER/README.md](09-DEVELOPER/README.md#testing) explains how to regenerate it.

### Operations
- [Deployment Guide](10-OPERATIONS/DEPLOYMENT_GUIDE.md) explains deployment and configuration.
- [Operational Runbook](10-OPERATIONS/OPERATIONAL_RUNBOOK.md) covers day-to-day operations.
- [Performance Optimization](10-OPERATIONS/PERFORMANCE-OPTIMIZATION.md) covers performance tuning.
- [Security Audit Preparation](10-OPERATIONS/SECURITY-AUDIT-PREPARATION.md) explains how to prepare for a security audit.

### Runbooks
These runbooks are for operators of the hosted Zelta deployment.
- [Bridge.xyz ramp](operations/bridge-ramp.md) covers the fiat ramp adapter, its webhooks and its operator commands.
- [Account balances](operations/ledger-balances.md) covers the single balance ledger, the one-time alignment at deploy and the daily balance check.
- [HyperSwitch deposits](operations/hyperswitch-deposits.md) covers the experimental card deposit rail, which is off by default.
- [In-app subscriptions](operations/iap-subscriptions.md) covers Apple App Store and Google Play subscriptions.
- [Lepo cards](operations/lepo-cards.md) covers the card pilot, its switches and the operator commands for top-ups and withdrawals.
- [MCP directory submissions](operations/mcp-directory-submissions.md) covers the public MCP server listings.
- [RAILGUN infrastructure](operations/railgun-infra.md) covers the services behind the on-device privacy engine.
- [Reviewer accounts](operations/reviewer-accounts.md) covers app-store review accounts.
- [Wallet sponsorship](operations/wallet-sponsorship.md) covers sponsored gas and Solana fees for wallet sends.

### Design patterns
- [Event Sourcing](12-PATTERNS/EVENT_SOURCING_BEST_PRACTICES.md) explains the event sourcing patterns.
- [Workflow Orchestration](12-PATTERNS/WORKFLOW_ORCHESTRATION.md) explains the workflow patterns.

### AI framework
- [Overview](13-AI-FRAMEWORK/00-Overview.md) introduces the AI framework.
- [MCP Integration](13-AI-FRAMEWORK/MCP_INTEGRATION.md) explains the Model Context Protocol integration.
- [MCP Tool Reference](13-AI-FRAMEWORK/05-MCP-Tool-Reference.md) lists the tools of the public MCP server. The catalog has 14 tools, and the production server exposes 10 of them.
- [Agent Creation](13-AI-FRAMEWORK/02-Agent-Creation.md) explains how to build AI agents.
- [Workflows](13-AI-FRAMEWORK/03-Workflows.md) explains AI workflow development.
- [API Reference](13-AI-FRAMEWORK/05-API-Reference.md) documents the AI API.

### Technical reference
- [Database Schema](14-TECHNICAL/DATABASE_SCHEMA.md) describes the data model.
- [Admin Dashboard](14-TECHNICAL/ADMIN_DASHBOARD.md) describes the Filament admin panel.
- [CGO admin resources](15-ADMINISTRATION/CGO_ADMIN_RESOURCES.md) describes the admin pages of the CGO demo module.
- The [CGO demo module](16-CGO/README.md) is documented in its own folder. It is a software demonstration and not an offer of securities.
- [Architecture Decision Records](adr/README.md) explain the main design choices.

### Troubleshooting
- [Common Issues](08-TROUBLESHOOTING/TROUBLESHOOTING.md) helps with common problems.

## Platform status

FinAegis is an open-source reference platform. The current release is v7.22.0, from 28 December 2026.

### Recent releases
- **v7.22.0** corrects many places that answered with sample data or said that work was done when nothing had happened. The payment package Laravel Cashier and the Redis client Predis are upgraded to their current major versions.
- **v7.21.1** updates the PHP and JavaScript packages to versions without the known serious security problems. FinAegis now needs PHP 8.4.1 or newer. The fee estimate for USDT on TRON uses the current price of the network.
- **v7.21.0** makes PostgreSQL 15 and newer a supported database for new installations. MySQL and MariaDB are supported as before. Composing and splitting a basket work, a new transfer returns the identifier of the booked transfer, and the Docker setup starts on MySQL and on PostgreSQL.
- **v7.20.16** repairs the history of money. The transaction history of an account, the compliance reports and the charts in the admin panel show the movements that the ledger booked. A wrong fraud verdict gives the account owner the earlier risk rating back, and every change of a fraud rule is recorded. Searches, email addresses and referral codes ignore letter case on PostgreSQL too. MySQL and MariaDB remain the supported databases.
- **v7.20.15** fixes the staff tools for fraud, the completion of governance polls and the deletion of assets. An asset with financial records can no longer be deleted, and a balance changes only through the ledger. The migrations now also run on PostgreSQL, but MySQL and MariaDB remain the supported databases.
- **v7.20.14** adds sanctions controls for SEPA payments after a legal review. Customers are checked against more lists by their verified identity, a confirmed match freezes the whole customer, and every hold gets a report task with a deadline. Decisions that release money need a second person. A transaction ban and the European Union rules on Russia are enforced. Everything stays off until SEPA is switched on.
- **v7.20.13** adds operations checks for an external monitor and an Operations page in the admin panel. It changes the SEPA payee name check after a legal review: a close match shows the name from the holder's identity check, and checks have daily limits that never stop a payment.
- **v7.20.12** limits what the Solana sponsor pays to open a receiver's token account. It opens one only for a send of at least 1 USDC or USDT, never again for a receiver who closed it, and only for an account that is older than 7 days or has received money on Solana. Any send below 0.01 is refused.
- **v7.20.11** fixes the Solana webhook. A tiny token amount sent as a number like 1.0E-6 no longer makes the whole batch fail, so the other transfers in it reach the activity feed and the phone.
- **v7.20.10** deletes the date of birth and the address that card applicants gave before the shorter card form, together with the Telescope records of those applications. The zelta.app footer names the company as Aegis Brightsmark Capital, and the legal texts keep the registered name.
- **v7.20.9** corrects the legal texts. The zelta.app cookie policy lists only the cookies that the site really sets, and its privacy notice lists the card application details that the shorter form asks for. Both privacy texts say that the web server deletes its request records after at most 15 days.
- **v7.20.8** asks for consent before Google Analytics loads, and the legal pages of the demo now describe the demo truthfully. The public pages share one design, the API reference covers SEPA, and the plugin marketplace lists the example plugins. A card withdrawal waits until the exchanged USDC is available, and the card sign-up form is shorter.
- **v7.20.7** finishes SEPA on Finventi. It adds recalls, nightly reconciliation, a second signature and account registration, and it can also handle SEPA Direct Debit, SWIFT and received T2 payments. The payee name check now uses Finventi's separate service. All of it is off by default.
- **v7.20.6** adds a second way to reach SEPA, through the Finventi payment platform. It is off by default. The status page now checks the app interface correctly, and the FinAegis home page has a new design.
- **v7.20.5** checks SEPA customers against the sanctions list every day and holds an ordinary payment to a listed name for an operator. Instant payments are no longer checked one by one, as the SEPA Regulation requires.
- **v7.20.4** can screen SEPA payments against the EU consolidated sanctions list, which is free and public. It is off by default.
- **v7.20.3** describes the SEPA connector on the public pages, with the status of each part.
- **v7.20.2** freezes an incoming SEPA payment from a name on the sanctions list instead of sending it back.
- **v7.20.1** adds SEPA pages to the web wallet of the demo, with a simulated bank that can pay a visitor.
- **v7.20.0** adds SEPA credit transfers and instant payments, tested against a simulator and switched off by default. It also lets an operator block an account.
- **v7.19.36** lets an operator show Zelta's prices early to chosen people and give Zelta Pro as a gift.
- **v7.19.35** adds Zelta's card price and top-up fee, built and switched off.
- **v7.19.34** accepts Google Play store notifications only from our own push account.
- **v7.19.33** adds the price list for the free plan and Zelta Pro and records the plan of each store purchase. Pro is not on sale yet.
- **v7.19.32** lets a Solana send reach someone who never held the token, and the send quote shows only what the sender pays.
- **v7.19.31** removes the custodial RAILGUN code, shows each EVM send once in the activity list and corrects the store ids for in-app purchases.
- **v7.19.30** closes seven security findings from an outside researcher and fixes Solana sends that failed for some users.
- **v7.19.29** makes the MCP server work again with a real sign-in and fixes several pages that answered with a server error.
- **v7.19.28** shows the dollar value of WETH, WBTC and SOL in the wallet app, using real market prices.
- **v7.19.27** keeps card sends to the wallet above the card provider's 10 USDC minimum and fixes the reconciliation reports page in the admin panel.
- **v7.19.26** lets operators switch cards on or off for a user in the admin panel or with `cards:pilot`, instead of editing the server settings.
- **v7.19.25** takes exchange rates and send costs from real market prices instead of the demo's made-up ones, and keeps the demo bar on finaegis.org from covering the site menu.
- **v7.19.24** tells wallet users about a failed send, a finished conversion and a sign-in on a new device, and lets bank transfers rely on Bridge's identity check alone.
- **v7.19.23** sends card owners a phone notification for payments, refunds and changes to their card, and lets Alchemy pay for EVM sends through its bundler.
- **v7.19.22** lets EVM sends turn to a second provider when the first one fails.
- **v7.19.21** lets card owners set a card PIN, and shows a card top-up in the wallet and in card activity while it is on its way.
- **v7.19.20** shows the card number on the card details page again, through the card partner's own page.
- **v7.19.19** asks Lepo to open a card only once, because each attempt can cost a fee.
- **v7.19.18** lets a user choose which card to get and hold a second card.
- **v7.19.17** redesigns the receipt for long transaction ids and shows conversions in the activity list.
- **v7.19.16** describes the card before it is issued: network, virtual or physical, phone wallets and fees.
- **v7.19.15** converts Polymarket USD that reached a wallet into USDC with one sponsored transaction.
- **v7.19.14** makes card top-ups finish when the card provider reports the deposit.
- **v7.19.13** brings security updates: patched dependencies, wallet and card hardening, and token limits for automatic payments in the PHP payment SDK.
- **v7.19.12** shows the real card top-up minimum at once, including the first-card fees.
- **v7.19.11** makes the first send from a smart account create the account, at the current gas price. Automatic payment in the PHP payment SDK is now off by default and needs a ceiling.
- **v7.19.10** keeps money on Polygon, Base, Arbitrum and Ethereum in a smart account the app can send from, watches deposits there, and adds phone notifications for cards.
- **v7.19.9** reads Lepo card payments in one shape and sends each payment, fee, decline and refund to the app at once. A declined payment carries a fixed code. People can also change their name in the app.
- **v7.19.8** finishes Lepo card approvals even when no webhook arrives and lets a user send documents again when the card issuer asks for them. It also adds the Card Applicants admin page and a new zelta.app home page.
- **v7.19.7** shows wallet balances on Polygon, Base, Arbitrum and Ethereum for accounts that sign in with an email code, and stops push notifications after sign-out.
- **v7.19.6** lets the onboarding state read the identity-check status from Lepo while the app waits, so the step moves on soon after the check is sent.
- **v7.19.5** lets the card identity check open Lepo's hosted page, marks a real submission on the return link and fixes small leftovers from the audit.
- **v7.19.4** removed the liquidity endpoints that need a position, restored the verbatim Apache 2.0 licence and licensed every SDK and tool under it.
- **v7.19.3** updated the documentation and the demo site, moved the last direct balance writes onto the ledger and removed the custodial RAILGUN Node bridge.
- **v7.19.0 to v7.19.2** moved every custodial balance change onto one posting service on the account's event stream. A daily check compares each balance with its stream. The app also gets per-user feature states from `GET /api/v1/mobile/features`, and the SSL pins endpoint now serves the shape the app reads.
- **v7.18.2 to v7.18.9** added card withdrawals to the user's wallet, which stay switched off. Password sign-in is off in production. API keys move money only within limits their owner sets, batch transfers are off in production, and nightly backups are encrypted and stored outside the server.
- **v7.18.1** fixed the card pilot after the card partner answered our questions. The identity check now gets the right SDK token and can start. Asset transfers, currency conversions and GCU demo trades now book the right amounts. The daily spending limit chosen when connecting an AI assistant is now saved. The admin Settings and Bank Allocations pages were repaired, and the Bank Operations and Audit Log pages, which could never work, were removed.
- **v7.18.0** added virtual cards through Lepo Finance for a closed pilot. Only users on the pilot list can open a card, and topping up a card from the wallet is built but stays switched off. The release also shows 3-D Secure codes in the app, keeps wallet sends with an unclear network result as submitted, and upgrades the code analyzers. It removed the liquidity add, remove and rebalance flow and the saving of bank accounts on the withdrawal page, because neither ever worked. It also removed the unused contact ticket service.
- **v7.17.1 and v7.17.0** are security releases. They fix the issues in advisories GHSA-rrfq-93h6-29wj and GHSA-385w-q6j4-5qw6.
- **v7.16.0** moved the RAILGUN privacy backend to a non-custodial design in which the device holds every key.

The [changelog](../CHANGELOG.md) has the full history.

### Historical material
- [archive/](archive/README.md) holds finished plans, old handovers, the 2024 phase reports and the old mobile screen mock-ups. They do not describe the current platform.
- [superpowers/](superpowers/) holds design specifications and implementation plans. Each records a design at the time it was written, so it is not current documentation.

### Earlier releases
- v7.x added ISO 20022, Open Banking, payment rails, the ledger and microfinance at the message layer, a Helm chart, Solana support, the public MCP server, non-custodial wallet sends, in-app subscriptions and the Bridge.xyz ramp adapter.
- v6.x added an experimental hybrid encryption service, card-issuing integration adapters, the developer ecosystem, the plugin marketplace and the SDKs. The hybrid encryption service is not a standard post-quantum scheme.
- v5.x added x402 micropayments, RAILGUN privacy, event streaming, rewards, a fiat ramp adapter and design system v2.
- v4.x added the GraphQL API, Event Store v2, the plugin marketplace and real-time subscriptions.
- v3.x added cross-chain and DeFi adapters and compliance readiness tooling. That tooling covers SOC 2 and PCI DSS evidence helpers and GDPR export and erasure. No certification is held.
- v2.x added multi-tenancy, hardware wallets, the mobile backend, the privacy layer, ERC-4337 and RegTech.
- v1.x laid the foundation with event sourcing, domain-driven design and the core banking domains.

*Named third-party providers: Integration adapters for third-party APIs; no partnership or endorsement implied.*

## Contributing to the docs

1. Put a new document in the numbered directory that fits its topic.
2. Write in plain language.
3. Include code examples where they help.
4. Update this index when you add a document.

---

Questions? [Open an issue](https://github.com/FinAegis/core-banking-prototype-laravel/issues) or start a [discussion](https://github.com/FinAegis/core-banking-prototype-laravel/discussions).
