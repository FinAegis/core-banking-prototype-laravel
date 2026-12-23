<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\CardIssuance\Providers\CardProviderSelector;
use App\Domain\CardIssuance\Providers\Lepo\LepoWithdrawals;
use App\Domain\Pricing\Services\PriceList;
use App\Domain\Sepa\Contracts\PayeeVerifier;
use App\Domain\Sepa\Contracts\SepaScreening;
use App\Domain\Sepa\Finventi\Rails\FinventiRails;
use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Screening\SanctionsListSources;
use App\Domain\User\Values\UserRoles;
use App\Domain\Wallet\Services\Send\SolanaSponsorSigner;
use App\Domain\Wallet\Services\Send\UserOpProviders;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Foundation\Application;
use Illuminate\Support\Env;
use RuntimeException;
use Throwable;

/**
 * ops:verify-env — deploy-time production preflight gate.
 *
 * Every production guard in this platform is lazy: IapReceiptPseudonymiser
 * hard-throws on the first IAP verify request, QuoteSigner refuses to sign the
 * first pricing quote, BridgeWebhookVerifier fails closed on the first ramp
 * webhook — all hours after the deploy looked green. This command front-loads
 * those guards into a single CI/CD gate that runs before traffic does.
 *
 * Exit semantics: exit 0 = safe to deploy, exit 1 = blocked. FAIL results only
 * block when the app environment is production (or when --strict is passed, so
 * staging pipelines can opt in). WARN never blocks; checks whose feature is
 * disabled report SKIP.
 *
 * The `switches` category lists the production switches for demo-only or
 * platform-billed surfaces (direct ledger funding, mock custodian, card
 * waitlist deposits, the investor page, generic gas sponsorship, SMS, the
 * MCP money and SMS tools, the trading engine, the legacy email and password
 * sign-up) and runtime module and plugin management by admins. Each WARNs while it is on or while its env var is
 * not set explicitly, so the operator sees the effective value. Two of them
 * block a production deploy while on, unless an acknowledgement confirms
 * them: direct ledger funding (LEDGER_DIRECT_FUNDING_ACKNOWLEDGED=true) and
 * MCP sms.send, which is billed to the platform
 * (MCP_TOOL_SMS_SEND_ACKNOWLEDGED=true). An explicit MCP_TOOL_*=true
 * (the env templates of v7.16.0 and earlier set the money tools to true)
 * overrides the production-off default, so the WARN says so; an MCP tool
 * that is on while the switch it needs (`requires_config`, e.g.
 * TRADING_ENABLED for exchange.trade) is off stays unavailable and WARNs
 * as inconsistent. API sign-ups (REGISTRATION_API_ENABLED) are a product
 * decision instead: either value passes, but leaving it unset FAILs,
 * because unset silently closes new sign-ups; with a cached config the
 * check reads registration.api_enabled_explicit. The switches are checked
 * whenever APP_ENV is not local, testing or demo (the environments where
 * they default to on), or with --strict.
 *
 * Password sign-in (AUTH_PASSWORD_LOGIN_ENABLED) is one of the production
 * switches. While it is off, `auth.admin_sign_in` checks that admins can
 * still sign in with the email code: it FAILs when the web email-code login
 * (MCP_WEB_PRIVY_LOGIN) is off, and when an admin has confirmed two-factor
 * authentication but no Privy identity yet, because the email code never
 * links such an account.
 */
class OpsVerifyEnvCommand extends Command
{
    protected $signature = 'ops:verify-env
        {--json : Machine-readable output}
        {--strict : Treat FAIL results as blocking even outside production}';

    protected $description = 'Production preflight: verify env/config guards at deploy time instead of on the first customer request';

    private const PASS = 'PASS';

    private const FAIL = 'FAIL';

    private const WARN = 'WARN';

    private const SKIP = 'SKIP';

    private const CATEGORY_CORE = 'core';

    private const CATEGORY_SECRETS = 'secrets';

    private const CATEGORY_BYPASSES = 'bypasses';

    private const CATEGORY_CONDITIONAL = 'conditional';

    private const CATEGORY_FILES = 'files';

    private const CATEGORY_SWITCHES = 'switches';

    /**
     * Production switches: config key => [env var, what is live while on].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const PRODUCTION_SWITCHES = [
        'ledger.direct_funding_enabled'      => ['LEDGER_DIRECT_FUNDING_ENABLED', 'the direct ledger funding endpoints (deposit/withdraw, BIAN, custodian transfer, reversal, basket exchange, ledger GraphQL mutations) move balances without a payment rail'],
        'custodians.connectors.mock.enabled' => ['CUSTODIAN_MOCK_ENABLED', 'the Mock Bank custodian connector is enabled in config (MockBankConnector::isPermitted() still never registers it in production)'],
        'cards.waitlist_deposit_enabled'     => ['CARDS_WAITLIST_DEPOSIT_ENABLED', 'POST /api/v1/cards/waitlist/deposit accepts card waitlist deposits'],
        'relayer.generic_sponsor_enabled'    => ['RELAYER_GENERIC_SPONSOR_ENABLED', 'REST /api/v1/relayer/sponsor and GraphQL sponsorTransaction spend platform gas'],
        'investor.page_enabled'              => ['INVESTOR_PAGE_ENABLED', 'the public /invest investor page and its lead form are served'],
        'sms.enabled'                        => ['SMS_ENABLED', 'POST /api/v1/sms/send and MCP sms.send send SMS billed to the platform'],
        'trading.enabled'                    => ['TRADING_ENABLED', 'the demo trading engine (order book, liquidity pools, GraphQL placeOrder, MCP exchange.trade) is live'],
        'modules.runtime_management_enabled' => ['ADMIN_RUNTIME_MANAGEMENT_ENABLED', 'admins can enable or disable modules and plugins at runtime (REST /api/v2/modules and /api/v2/plugins, GraphQL plugin mutations, admin panel), and a runtime module change overrides MODULES_DISABLED'],
        'registration.password_api_enabled'  => ['REGISTRATION_PASSWORD_API_ENABLED', 'the legacy email and password sign-up (POST /api/auth/register, /api/v2/auth/register) and social sign-up create accounts whose email nobody verified, while REGISTRATION_API_ENABLED is on'],
        'auth.password_login_enabled'        => ['AUTH_PASSWORD_LOGIN_ENABLED', 'anyone can sign in and reset a password with an email address and a password (web /login, /admin/login, POST /api/auth/login and /api/v2/auth/login), next to the Privy email code'],
    ];

    /**
     * Production switches that FAIL in production while on, unless the
     * operator confirms them: config key => [acknowledgement config key,
     * acknowledgement env var].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const ACKNOWLEDGED_SWITCHES = [
        'ledger.direct_funding_enabled' => ['ledger.direct_funding_acknowledged', 'LEDGER_DIRECT_FUNDING_ACKNOWLEDGED'],
        'mcp.tools.sms.send'            => ['mcp.sms_send_acknowledged', 'MCP_TOOL_SMS_SEND_ACKNOWLEDGED'],
    ];

    /**
     * Product switches: an explicit operator decision. Either value passes;
     * unset FAILs. Config key => [env var, effect while on, effect while off,
     * config key that records whether the env var was set (read when the
     * config is cached)].
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    private const PRODUCT_SWITCHES = [
        'registration.api_enabled' => [
            'REGISTRATION_API_ENABLED',
            'new accounts can be created through the API, Privy and social sign-up',
            'new accounts cannot be created through the API, Privy or social sign-up (403 ERR_REG_001)',
            'registration.api_enabled_explicit',
        ],
    ];

    /**
     * MCP tools that move internal ledger balances or are billed to the
     * platform: tool name => [env var, what is live while on].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const MCP_MONEY_TOOLS = [
        'account.create'   => ['MCP_TOOL_ACCOUNT_CREATE', 'the MCP account.create tool moves internal ledger balances'],
        'payment.transfer' => ['MCP_TOOL_PAYMENT_TRANSFER', 'the MCP payment.transfer tool moves internal ledger balances'],
        'exchange.trade'   => ['MCP_TOOL_EXCHANGE_TRADE', 'the MCP exchange.trade tool moves internal ledger balances'],
        'sms.send'         => ['MCP_TOOL_SMS_SEND', 'the MCP sms.send tool sends SMS billed to the platform while SMS_ENABLED is on'],
    ];

    /** @var list<array{name: string, category: string, result: string, detail: string}> */
    private array $checks = [];

    public function handle(SolanaSponsorSigner $solanaSponsor): int
    {
        $this->checks = [];
        $isProduction = $this->laravel->environment('production');

        $this->checkCore($isProduction);
        $this->checkSecrets();
        $this->checkBypasses();
        $this->checkConditional($solanaSponsor);
        $this->checkLepoCardProvider();
        $this->checkFiles();
        $this->checkProductionSwitches();
        $this->checkAdminSignIn();

        $failed = array_values(array_filter(
            $this->checks,
            static fn (array $check): bool => $check['result'] === self::FAIL,
        ));
        $blocking = $failed !== [] && ($isProduction || (bool) $this->option('strict'));

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode([
                'status' => $blocking ? 'fail' : 'pass',
                'checks' => $this->checks,
            ], JSON_UNESCAPED_SLASHES));
        } else {
            $this->renderHuman($failed, $blocking);
        }

        return $blocking ? self::FAILURE : self::SUCCESS;
    }

    // ── Category: core ───────────────────────────────────────────────────

    private function checkCore(bool $isProduction): void
    {
        if ((bool) config('app.debug', false)) {
            $this->add(self::CATEGORY_CORE, 'app.debug', self::FAIL, 'APP_DEBUG=true leaks stack traces, config values and SQL to end users — set APP_DEBUG=false.');
        } else {
            $this->add(self::CATEGORY_CORE, 'app.debug', self::PASS);
        }

        if ($this->configString('app.key') === '') {
            $this->add(self::CATEGORY_CORE, 'app.key', self::FAIL, 'APP_KEY is empty — encryption and signed cookies are broken. Generate with `php artisan key:generate`.');
        } else {
            $this->add(self::CATEGORY_CORE, 'app.key', self::PASS);
        }

        if ($isProduction) {
            $this->add(self::CATEGORY_CORE, 'app.env', self::PASS, 'APP_ENV=production');
        } else {
            $this->add(self::CATEGORY_CORE, 'app.env', self::WARN, sprintf(
                'APP_ENV=%s — expected production. FAIL results are non-blocking here unless --strict is passed.',
                $this->environmentName(),
            ));
        }

        $this->checkTenancyDatabase();
    }

    /**
     * The tenancy connections have settings of their own. A PostgreSQL
     * installation that leaves them on MariaDB fails on the first tenant query.
     */
    private function checkTenancyDatabase(): void
    {
        $isPostgres = fn (string $connection): bool => $this->configString("database.connections.{$connection}.driver") === 'pgsql';
        $default = $this->configString('database.default');

        foreach (['TENANCY_CENTRAL_CONNECTION' => 'central_connection', 'TENANCY_TEMPLATE_CONNECTION' => 'template_tenant_connection'] as $key => $setting) {
            $connection = $this->configString("tenancy.database.{$setting}");

            if ($isPostgres($connection) !== $isPostgres($default)) {
                $this->add(self::CATEGORY_CORE, 'database.tenancy', self::FAIL, sprintf(
                    '%s=%s does not use the same kind of database as DB_CONNECTION=%s. Every tenant query fails. Set it to %s.',
                    $key,
                    $connection,
                    $default,
                    $default,
                ));

                return;
            }
        }

        $this->add(self::CATEGORY_CORE, 'database.tenancy', self::PASS);
    }

    // ── Category: secrets ────────────────────────────────────────────────

    private function checkSecrets(): void
    {
        $this->requireNonEmpty(
            self::CATEGORY_SECRETS,
            'subscription.iap.receipt_pepper',
            'IAP_RECEIPT_PEPPER is empty — IapReceiptPseudonymiser hard-throws on the first /api/v1/subscription/iap/verify request. Generate with `openssl rand -hex 32` (one-way: never rotate).',
        );

        $this->requireNonEmpty(
            self::CATEGORY_SECRETS,
            'services.stripe.trial_fingerprint_pepper',
            'TRIAL_FINGERPRINT_PEPPER is empty — trial-card fingerprint hashing fails on the first trial signup. Generate with `openssl rand -hex 32`.',
        );

        $this->requireNonEmpty(
            self::CATEGORY_SECRETS,
            'services.pricing.quote_pepper',
            'PRICING_QUOTE_PEPPER is empty — QuoteSigner refuses to sign on the first pricing quote. Generate with `openssl rand -hex 32`.',
        );

        $this->requireNonEmpty(
            self::CATEGORY_SECRETS,
            'mobile.biometric_jwt.secret',
            'BIOMETRIC_JWT_SECRET is empty — biometric JWT signing fails on the first mobile biometric login. Set a random secret of at least 32 bytes.',
        );
    }

    // ── Category: bypasses ───────────────────────────────────────────────

    private function checkBypasses(): void
    {
        if ((bool) config('subscription.iap.apple_jws_verification_bypass', false)) {
            $this->add(self::CATEGORY_BYPASSES, 'subscription.iap.apple_jws_verification_bypass', self::FAIL, 'APPLE_JWS_VERIFICATION_BYPASS=true disables Apple receipt chain validation — any authenticated user can forge a Pro subscription. Staging-only; must be false in production.');
        } else {
            $this->add(self::CATEGORY_BYPASSES, 'subscription.iap.apple_jws_verification_bypass', self::PASS);
        }

        $this->checkBridgeWebhookCredentials();
        $this->checkOndatoWebhookSecret();

        $this->requireFalse(self::CATEGORY_BYPASSES, 'demo.mode', 'demo.mode is true — the DemoMode middleware treats the whole app as a demo (blocked webhooks, demo banner). Must be off in production.');
        $this->requireFalse(self::CATEGORY_BYPASSES, 'demo.sandbox.enabled', 'SANDBOX_MODE=true routes payments through SandboxPaymentService instead of the production rail. Must be false in production.');
        $this->checkDemoFeatureToggles();

        $this->requireFalse(self::CATEGORY_BYPASSES, 'keymanagement.demo_mode', 'KEY_MANAGEMENT_DEMO_MODE resolves to true (config default is true) — a simulated HSM signs in place of the real cloud HSM. Set KEY_MANAGEMENT_DEMO_MODE=false explicitly.');
        $this->requireFalse(self::CATEGORY_BYPASSES, 'exchange.providers.mock.enabled', 'EXCHANGE_MOCK_ENABLED is true — exchange rates come from the demo mock provider (made-up prices such as ETH at 3000 USD). Remove it; production uses the Alchemy and ECB providers.');
        $this->requireFalse(self::CATEGORY_BYPASSES, 'regtech.demo_mode', 'REGTECH_DEMO_MODE resolves to true (config default is true) — regulatory filings/screening run in demo mode. Set REGTECH_DEMO_MODE=false explicitly.');
        $this->requireFalse(self::CATEGORY_BYPASSES, 'ai.demo_mode', 'AI_DEMO_MODE is true — AI services return canned demo output. Remove it or set AI_DEMO_MODE=false (off is the production default).');
        $this->requireFalse(self::CATEGORY_BYPASSES, 'compliance-certification.soc2.demo_mode', 'SOC2_DEMO_MODE=true — the SOC 2 evidence endpoint returns fabricated audit data stamped as production (collectEvidence() also throws in prod). Set SOC2_DEMO_MODE=false.');
    }

    private function checkBridgeWebhookCredentials(): void
    {
        $routing = config('kyc.routing');
        $routesToBridge = is_array($routing) && in_array('bridge', $routing, true);

        if (! $routesToBridge) {
            $this->add(self::CATEGORY_BYPASSES, 'kyc.providers.bridge', self::SKIP, 'No KYC purpose routes to the bridge provider (kyc.routing).');

            return;
        }

        $missing = [];

        if ($this->configString('kyc.providers.bridge.api_key') === '') {
            $missing[] = 'BRIDGE_API_KEY';
        }

        if (
            $this->configString('kyc.providers.bridge.webhook_public_key') === ''
            && $this->configString('kyc.providers.bridge.webhook_secret') === ''
        ) {
            $missing[] = 'BRIDGE_WEBHOOK_PUBLIC_KEY (or legacy BRIDGE_WEBHOOK_SECRET)';
        }

        if ($missing !== []) {
            $this->add(self::CATEGORY_BYPASSES, 'kyc.providers.bridge', self::FAIL, sprintf(
                'Bridge is the active ramp/KYC provider but %s empty. With no webhook credential BridgeWebhookVerifier rejects every webhook (401) in production — KYC approvals and ramp activity never land.',
                implode(' and ', $missing) . (count($missing) > 1 ? ' are' : ' is'),
            ));

            return;
        }

        $this->add(self::CATEGORY_BYPASSES, 'kyc.providers.bridge', self::PASS);
    }

    /**
     * Outside local and testing, OndatoService refuses every webhook without
     * a valid signature, so a configured Ondato needs its webhook secret or
     * no KYC result ever lands.
     */
    private function checkOndatoWebhookSecret(): void
    {
        $configured = $this->configString('services.ondato.application_id') !== ''
            || $this->configString('services.ondato.secret') !== '';

        if (! $configured) {
            $this->add(self::CATEGORY_BYPASSES, 'services.ondato.webhook_secret', self::SKIP, 'Ondato is not configured (ONDATO_APPLICATION_ID and ONDATO_SECRET are empty).');

            return;
        }

        $this->requireNonEmpty(
            self::CATEGORY_BYPASSES,
            'services.ondato.webhook_secret',
            'Ondato is configured but ONDATO_WEBHOOK_SECRET is empty. Outside local and testing every Ondato webhook is refused (401), so KYC and TrustCert results never arrive. Set it to the webhook secret from the Ondato dashboard.',
        );
    }

    private function checkDemoFeatureToggles(): void
    {
        $features = config('demo.features');
        $enabled = [];

        if (is_array($features)) {
            foreach ($features as $feature => $value) {
                if ((bool) $value) {
                    $enabled[] = (string) $feature;
                }
            }
        }

        if ($enabled !== []) {
            $this->add(self::CATEGORY_BYPASSES, 'demo.features', self::FAIL, sprintf(
                'Demo feature toggles enabled: %s. These default to true — set DEMO_INSTANT_DEPOSITS, DEMO_SKIP_KYC, DEMO_MOCK_EXTERNAL_APIS, DEMO_FIXED_EXCHANGE_RATES and DEMO_AUTO_APPROVE to false in production.',
                implode(', ', $enabled),
            ));

            return;
        }

        $this->add(self::CATEGORY_BYPASSES, 'demo.features', self::PASS);
    }

    // ── Category: conditional ────────────────────────────────────────────

    /**
     * Lepo Finance (virtual cards). In use when it is the default card issuer
     * or an API key is set. Without the key every card call fails; without the
     * webhook secret every Lepo webhook is refused outside local and testing,
     * so identity, card and funding updates never arrive.
     */
    private function checkLepoCardProvider(): void
    {
        $enabled = in_array('lepo', CardProviderSelector::listFromConfig('cardissuance.providers.enabled'), true);
        $inUse = $enabled
            || $this->configString('cardissuance.default_issuer') === 'lepo'
            || $this->configString('cardissuance.issuers.lepo.api_key') !== '';

        if (! $inUse) {
            $this->add(self::CATEGORY_CONDITIONAL, 'cards.lepo', self::SKIP, 'Lepo is not an enabled card provider (CARD_PROVIDERS_ENABLED) nor the card issuer (CARD_ISSUER), and LEPO_API_KEY is empty.');

            return;
        }

        $missing = [];
        if ($this->configString('cardissuance.issuers.lepo.api_key') === '') {
            $missing[] = 'LEPO_API_KEY';
        }

        if ($this->configString('cardissuance.issuers.lepo.webhook_secret') === '') {
            $missing[] = 'LEPO_WEBHOOK_SECRET';
        }

        if ($missing !== []) {
            $this->add(self::CATEGORY_CONDITIONAL, 'cards.lepo', self::FAIL, sprintf(
                'Lepo is in use but %s %s empty. Card calls fail without the API key, and every Lepo webhook is refused (401) without the webhook secret. Set them from the Lepo partner portal (API keys, Endpoints).',
                implode(' and ', $missing),
                count($missing) === 1 ? 'is' : 'are',
            ));

            return;
        }

        if ($this->configString('cardissuance.issuers.lepo.card_type_id_virtual') === '') {
            $this->add(self::CATEGORY_CONDITIONAL, 'cards.lepo', self::WARN, 'LEPO_CARD_TYPE_ID_VIRTUAL is empty, so virtual cards cannot be opened. Set it to the consumer virtual card type of the Lepo tier.');

            return;
        }

        $second = array_filter([
            'LEPO_CARD_PRODUCT_2_ID'      => $this->configString('cardissuance.issuers.lepo.product_2.id'),
            'LEPO_CARD_PRODUCT_2_NAME'    => $this->configString('cardissuance.issuers.lepo.product_2.name'),
            'LEPO_CARD_PRODUCT_2_TYPE_ID' => $this->configString('cardissuance.issuers.lepo.product_2.card_type_id'),
        ], static fn (string $value): bool => $value === '');
        if (count($second) > 0 && count($second) < 3) {
            $this->add(self::CATEGORY_CONDITIONAL, 'cards.lepo', self::WARN, sprintf('The second card is only partly set, so it is not offered. Set %s, or clear all LEPO_CARD_PRODUCT_2_* values.', implode(', ', array_keys($second))));

            return;
        }

        $emptyPilot = $enabled
            && (bool) config('cardissuance.providers.lepo_pilot_only', true)
            && CardProviderSelector::listFromConfig('cardissuance.providers.lepo_pilot_users') === [];

        if ($emptyPilot) {
            $this->add(self::CATEGORY_CONDITIONAL, 'cards.lepo', self::WARN, 'Lepo cards are on in pilot mode but CARD_PROVIDER_LEPO_PILOT_USERS is empty, so nobody can get a card. Add the pilot users or set CARD_PROVIDER_LEPO_PILOT_ONLY=false.');

            return;
        }

        if (LepoWithdrawals::enabled()) {
            $missing = array_values(array_filter(
                CardProviderSelector::listFromConfig('cardissuance.providers.lepo_withdrawal_networks'),
                static fn (string $network): bool => LepoWithdrawals::chainCode($network) === null,
            ));
            if ($missing !== []) {
                $this->add(self::CATEGORY_CONDITIONAL, 'cards.lepo', self::WARN, sprintf('CARD_WITHDRAWALS_ENABLED is on but LEPO_WITHDRAWAL_CHAIN_CODES has no chain code for %s, so withdrawals on that network are refused. Set the codes confirmed with the pilot user.', implode(', ', $missing)));

                return;
            }
        }

        $this->add(self::CATEGORY_CONDITIONAL, 'cards.lepo', self::PASS);
    }

    private function checkConditional(SolanaSponsorSigner $solanaSponsor): void
    {
        if ((bool) config('hyperswitch.enabled', false)) {
            $missing = [];

            if ($this->configString('hyperswitch.api_key') === '') {
                $missing[] = 'HYPERSWITCH_API_KEY';
            }

            if ($this->configString('hyperswitch.webhook_secret') === '') {
                $missing[] = 'HYPERSWITCH_WEBHOOK_SECRET';
            }

            if ($missing !== []) {
                $this->add(self::CATEGORY_CONDITIONAL, 'hyperswitch.credentials', self::FAIL, sprintf(
                    'HYPERSWITCH_ENABLED=true but %s empty — card deposits route to HyperSwitch and either fail at intent creation or webhook credits are rejected as unverifiable.',
                    implode(' and ', $missing) . (count($missing) > 1 ? ' are' : ' is'),
                ));
            } else {
                $this->add(self::CATEGORY_CONDITIONAL, 'hyperswitch.credentials', self::PASS);
            }
        } else {
            $this->add(self::CATEGORY_CONDITIONAL, 'hyperswitch.credentials', self::SKIP, 'HYPERSWITCH_ENABLED=false — Stripe remains the deposit rail.');
        }

        if (config('cardissuance.default_issuer') === 'fincard') {
            $required = [
                'FINCARD_TENANT_ID'          => 'cardissuance.issuers.fincard.tenant_id',
                'FINCARD_USERNAME'           => 'cardissuance.issuers.fincard.username',
                'FINCARD_PASSWORD'           => 'cardissuance.issuers.fincard.password',
                'FINCARD_WEBHOOK_PUBLIC_KEY' => 'cardissuance.issuers.fincard.webhook_public_key',
            ];
            $missing = [];
            foreach ($required as $env => $key) {
                if ($this->configString($key) === '') {
                    $missing[] = $env;
                }
            }

            if ($missing !== []) {
                $this->add(self::CATEGORY_CONDITIONAL, 'fincard.credentials', self::FAIL, sprintf(
                    'CARD_ISSUER=fincard but %s empty — the card issuer cannot authenticate to FinCard%s.',
                    implode(', ', $missing),
                    in_array('FINCARD_WEBHOOK_PUBLIC_KEY', $missing, true)
                        ? ' and inbound webhooks would be rejected as unverifiable'
                        : '',
                ));
            } else {
                $this->add(self::CATEGORY_CONDITIONAL, 'fincard.credentials', self::PASS);
            }
        } else {
            $this->add(self::CATEGORY_CONDITIONAL, 'fincard.credentials', self::SKIP, 'CARD_ISSUER is not fincard.');
        }

        if ($solanaSponsor->isEnabled()) {
            try {
                $address = $solanaSponsor->publicKeyBase58();
                $this->add(self::CATEGORY_CONDITIONAL, 'wallet.solana.sponsor.secret_key', self::PASS, sprintf('Sponsor fee-payer address %s.', $address));
            } catch (RuntimeException $e) {
                $this->add(self::CATEGORY_CONDITIONAL, 'wallet.solana.sponsor.secret_key', self::FAIL, $e->getMessage() . ' Every sponsored Solana send would fail at signing time.');
            }
        } else {
            $this->add(self::CATEGORY_CONDITIONAL, 'wallet.solana.sponsor.secret_key', self::SKIP, 'WALLET_SOLANA_SPONSOR_SECRET_KEY not set — Solana sends fall back to sender-pays-fee.');
        }

        if ($this->configString('services.helius.api_key') === '') {
            $this->add(self::CATEGORY_CONDITIONAL, 'services.helius.api_key', self::WARN, 'HELIUS_API_KEY is empty — Solana webhook sync, balance lookups and transaction backfill will fail if the Solana wallet surface is live.');
        } else {
            $this->add(self::CATEGORY_CONDITIONAL, 'services.helius.api_key', self::PASS);
        }

        if ((bool) config('mobile.attestation.enabled', false)) {
            $missing = [];
            $required = [
                'mobile.attestation.apple.team_id'           => 'APPLE_TEAM_ID',
                'mobile.attestation.apple.bundle_id'         => 'APPLE_BUNDLE_ID',
                'mobile.attestation.google.package_name'     => 'GOOGLE_PACKAGE_NAME',
                'mobile.attestation.google.decryption_key'   => 'GOOGLE_INTEGRITY_DECRYPTION_KEY',
                'mobile.attestation.google.verification_key' => 'GOOGLE_INTEGRITY_VERIFICATION_KEY',
            ];

            foreach ($required as $configKey => $envName) {
                if ($this->configString($configKey) === '') {
                    $missing[] = $envName;
                }
            }

            if ($missing !== []) {
                $this->add(self::CATEGORY_CONDITIONAL, 'mobile.attestation', self::FAIL, sprintf(
                    'MOBILE_ATTESTATION_ENABLED=true but missing: %s — device attestation rejects every client.',
                    implode(', ', $missing),
                ));
            } else {
                $this->add(self::CATEGORY_CONDITIONAL, 'mobile.attestation', self::PASS);
            }
        } else {
            $this->add(self::CATEGORY_CONDITIONAL, 'mobile.attestation', self::SKIP, 'MOBILE_ATTESTATION_ENABLED=false.');
        }

        $this->checkBackupDestination();

        if ((bool) config('privy.web_login_enabled', false)) {
            $missing = [];
            $required = [
                'privy.app_id'     => 'PRIVY_APP_ID',
                'privy.app_secret' => 'PRIVY_APP_SECRET',
                'privy.jwks_url'   => 'PRIVY_JWKS_URL',
            ];

            foreach ($required as $configKey => $envName) {
                if ($this->configString($configKey) === '') {
                    $missing[] = $envName;
                }
            }

            if ($missing !== []) {
                $this->add(self::CATEGORY_CONDITIONAL, 'privy.web_login', self::FAIL, sprintf(
                    'MCP_WEB_PRIVY_LOGIN=true but missing: %s — the web /login surface 500s on the first OTP request.',
                    implode(', ', $missing),
                ));
            } else {
                $this->add(self::CATEGORY_CONDITIONAL, 'privy.web_login', self::PASS);
            }
        } else {
            $this->add(self::CATEGORY_CONDITIONAL, 'privy.web_login', self::SKIP, 'MCP_WEB_PRIVY_LOGIN=false — legacy Jetstream login in use.');
        }

        $this->checkPrivacyProviders();
        $this->checkSepaTransport();
        $this->checkFinventiSigning();
        $this->checkFinventiAccounts();
        $this->checkFinventiVopDirectory();
        $this->checkSepaProviders();
        $this->checkSepaIdentity();
        $this->checkSepaFourEyes();
        $this->checkSepaOnCall();
        $this->checkFinventiRails();
        $this->checkPimlicoBundlerUrl();
        $this->checkUserOpProviders();
        $this->checkPriceNotice();
        $this->checkWalletOwnershipVerification();
    }

    /**
     * Zelta's fees need the notice our Terms promise: the new Terms and the
     * price page go live on PRICING_NOTICE_AT, and PRICING_STARTS_AT must be
     * at least 30 days later. The global fee switch FAILs while it is on
     * before a start day that had that notice (2026-12-08 it was switched on
     * without one). A notice day that does not count only WARNs: the new
     * text then stays hidden, which breaks nothing.
     */
    private function checkPriceNotice(): void
    {
        $priceList = $this->laravel->make(PriceList::class);
        $startsAt = $priceList->startsAt();

        if ((bool) config('pricing.topup_fees.enabled') && ! $priceList->pricesInForce()) {
            $this->add(self::CATEGORY_CONDITIONAL, 'pricing.notice', self::FAIL, 'PRICING_TOPUP_FEES_ENABLED is on, but Zelta fees may be charged only from a PRICING_STARTS_AT that has passed and was announced on a PRICING_NOTICE_AT at least 30 days before it. Switch it off until then; per-person early prices are not affected.');

            return;
        }

        $rawStart = config('pricing.price_list.starts_at');
        if (is_string($rawStart) && trim($rawStart) !== '' && $startsAt === null) {
            $this->add(self::CATEGORY_CONDITIONAL, 'pricing.notice', self::WARN, 'PRICING_STARTS_AT is set but is not a calendar date (for example 2027-01-16T00:00:00Z), so the prices never start and Zelta Pro stays hidden.');

            return;
        }

        $problem = $priceList->noticeProblem();
        if ($problem !== null) {
            $this->add(self::CATEGORY_CONDITIONAL, 'pricing.notice', self::WARN, $problem . ' The new Terms and the price page stay hidden until it is fixed.');

            return;
        }

        $noticeAt = $priceList->noticeAt();
        $this->add(self::CATEGORY_CONDITIONAL, 'pricing.notice', self::PASS, $noticeAt === null
            ? 'No price notice is set, and the Zelta fee switch is off.'
            : sprintf('The new Terms and the price page show from %s; the prices start on %s.', $noticeAt->toIso8601String(), $startsAt?->toIso8601String()));
    }

    /**
     * WALLET_EVM_USEROP_PROVIDERS lists who sponsors EVM sends, in order. A
     * listed provider that is not set up is skipped silently at send time,
     * so the fallback would not be there when Pimlico fails.
     */
    private function checkUserOpProviders(): void
    {
        $listed = config('wallet.evm.userop_providers');
        $names = is_array($listed)
            ? array_values(array_unique(array_filter(array_map(
                static fn (mixed $name): string => is_scalar($name) ? strtolower(trim((string) $name)) : '',
                $listed,
            ))))
            : [];

        $unknown = array_diff($names, [UserOpProviders::PIMLICO, UserOpProviders::ALCHEMY]);
        if ($unknown !== []) {
            $this->add(self::CATEGORY_CONDITIONAL, 'wallet.evm.userop_providers', self::FAIL, sprintf(
                'WALLET_EVM_USEROP_PROVIDERS names %s; only pimlico and alchemy are known.',
                implode(', ', $unknown),
            ));

            return;
        }

        if (in_array(UserOpProviders::ALCHEMY, $names, true) && ! UserOpProviders::configured(UserOpProviders::ALCHEMY)) {
            $this->add(self::CATEGORY_CONDITIONAL, 'wallet.evm.userop_providers', self::FAIL, 'Alchemy is listed in WALLET_EVM_USEROP_PROVIDERS, but ALCHEMY_BUNDLER_API_KEY (or ALCHEMY_API_KEY) or ALCHEMY_GAS_POLICY_ID is empty, so sends have no fallback.');

            return;
        }

        $mode = strtolower(trim((string) config('relayer.alchemy.sponsorship', 'paymaster')));
        if (in_array(UserOpProviders::ALCHEMY, $names, true) && ! in_array($mode, ['paymaster', 'bundler'], true)) {
            $this->add(self::CATEGORY_CONDITIONAL, 'wallet.evm.userop_providers', self::FAIL, 'ALCHEMY_GAS_SPONSORSHIP must be paymaster or bundler.');

            return;
        }

        $this->add(self::CATEGORY_CONDITIONAL, 'wallet.evm.userop_providers', self::PASS, $names === [] || $names === [UserOpProviders::PIMLICO]
            ? 'EVM sends use Pimlico only, with no fallback.'
            : 'EVM sends try ' . implode(', then ', $names) . '.');
    }

    /**
     * PIMLICO_BUNDLER_URL is optional: empty, EthRpcClient derives the
     * per-chain endpoint. A pinned URL serves one chain only, so it misroutes
     * every other network's bundler calls when several EVM networks are on.
     */
    private function checkPimlicoBundlerUrl(): void
    {
        if ($this->configString('relayer.pimlico.bundler_url') === '') {
            $this->add(self::CATEGORY_CONDITIONAL, 'relayer.pimlico.bundler_url', self::PASS, 'PIMLICO_BUNDLER_URL is empty — the bundler URL is derived per chain.');

            return;
        }

        $networks = config('wallet.evm.enabled_networks');
        $networks = is_array($networks)
            ? array_values(array_unique(array_filter(array_map(
                static fn (mixed $network): string => is_scalar($network) ? strtolower(trim((string) $network)) : '',
                $networks,
            ))))
            : [];

        if (count($networks) > 1) {
            $this->add(self::CATEGORY_CONDITIONAL, 'relayer.pimlico.bundler_url', self::WARN, sprintf(
                'PIMLICO_BUNDLER_URL is set while %d EVM networks are enabled (WALLET_SEND_EVM_NETWORKS=%s) — a pinned bundler URL serves one chain, so every other network\'s UserOps go to the wrong chain. Leave PIMLICO_BUNDLER_URL empty.',
                count($networks),
                implode(',', $networks),
            ));

            return;
        }

        $this->add(self::CATEGORY_CONDITIONAL, 'relayer.pimlico.bundler_url', self::PASS, 'PIMLICO_BUNDLER_URL is pinned and at most one EVM network is enabled.');
    }

    /**
     * POST /api/v1/wallet/addresses checks each new address against the
     * caller's Privy wallets. `monitor` (the release default) and `off` only
     * log a mismatch, so production WARNs until the logs show real users pass
     * and the operator switches to `enforce`. `enforce` needs the Privy server
     * credentials, otherwise every new registration fails closed (503).
     */
    private function checkWalletOwnershipVerification(): void
    {
        $name = 'wallet.address_registration.ownership_verification';
        $mode = strtolower($this->configString($name));
        $mode = in_array($mode, ['enforce', 'monitor', 'off'], true) ? $mode : 'monitor';

        if ($mode === 'enforce') {
            $missing = [];

            foreach (['privy.app_id' => 'PRIVY_APP_ID', 'privy.app_secret' => 'PRIVY_APP_SECRET'] as $configKey => $envName) {
                if ($this->configString($configKey) === '') {
                    $missing[] = $envName;
                }
            }

            if ($missing !== []) {
                $this->add(self::CATEGORY_CONDITIONAL, $name, self::FAIL, sprintf(
                    'WALLET_ADDRESS_OWNERSHIP_VERIFICATION=enforce but missing: %s. Every new wallet address registration fails closed (503 ADDRESS_VERIFICATION_UNAVAILABLE).',
                    implode(', ', $missing),
                ));

                return;
            }

            $this->add(self::CATEGORY_CONDITIONAL, $name, self::PASS, 'WALLET_ADDRESS_OWNERSHIP_VERIFICATION=enforce.');

            return;
        }

        if (! $this->laravel->environment('production')) {
            $this->add(self::CATEGORY_CONDITIONAL, $name, self::SKIP, sprintf('WALLET_ADDRESS_OWNERSHIP_VERIFICATION=%s (checked in production only).', $mode));

            return;
        }

        $this->add(self::CATEGORY_CONDITIONAL, $name, self::WARN, sprintf(
            'WALLET_ADDRESS_OWNERSHIP_VERIFICATION=%s: POST /api/v1/wallet/addresses does not refuse an address that is not one of the caller\'s Privy wallets; mismatches are only logged ("wallet.addresses: submitted address is not a wallet of the caller\'s Privy account"). Switch to enforce once those logs show that real users pass.',
            $mode,
        ));
    }

    /**
     * RAILGUN privacy providers.
     *
     * Phase 3 of the non-custodial RAILGUN migration removed the server-side
     * RAILGUN provider (bridge client, server-held seed, server-side proving).
     * The device now runs the RAILGUN engine. A deploy that still sets
     * ZK_PROVIDER or MERKLE_PROVIDER to 'railgun' gets the demo services
     * without any error, so flag it here.
     */
    /**
     * SEPA credit transfers: the built-in CENTROlink simulator moves no real
     * money, so it must never run in production, and a live setup needs the
     * participant's BIC and bank code.
     */
    private function checkSepaTransport(): void
    {
        if (! (bool) config('sepa.enabled', false)) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.transport', self::SKIP, 'SEPA payments are off (SEPA_ENABLED=false).');

            return;
        }

        $transport = $this->configString('sepa.transport');
        if ($transport === 'simulator' && $this->laravel->environment('production')) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.transport', self::FAIL, 'SEPA_TRANSPORT=simulator moves no real money and must not run in production. Use the CENTROlink transport of your participant connection, or set SEPA_ENABLED=false.');

            return;
        }

        $missing = array_values(array_filter([
            $this->configString('sepa.participant_bic') === '' ? 'SEPA_PARTICIPANT_BIC' : null,
            preg_match('/^\d{5}$/', $this->configString('sepa.bank_code')) === 1 ? null : 'SEPA_BANK_CODE (five digits)',
        ]));
        if ($transport === 'finventi') {
            $missing = array_merge($missing, $this->finventiMissing());
        }

        if ($missing !== []) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.transport', self::FAIL, 'SEPA payments are on, but these are missing: ' . implode(', ', $missing) . '.');

            return;
        }

        if ($transport === 'finventi' && $this->laravel->environment('production') && $this->finventiUsesSandbox()) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.transport', self::FAIL, 'SEPA_TRANSPORT=finventi points at the Finventi sandbox, which moves no real money. Set SEPA_FINVENTI_ENVIRONMENT=production with the production SEPA_FINVENTI_AUTH_URL and SEPA_FINVENTI_API_URL, or set SEPA_ENABLED=false.');

            return;
        }

        $this->add(self::CATEGORY_CONDITIONAL, 'sepa.transport', self::PASS, "SEPA payments are on with the {$transport} transport.");
    }

    /**
     * The second signature for payments Finventi holds in TO_SIGN. It needs
     * both halves of a signing client, and Finventi refuses a signature by
     * the client that created the payment.
     */
    private function checkFinventiSigning(): void
    {
        $id = $this->configString('sepa.finventi.signing_client_id');
        $secret = $this->configString('sepa.finventi.signing_client_secret');
        if ($id === '' && $secret === '') {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi.signing', self::SKIP, 'No Finventi signing client is set (SEPA_FINVENTI_SIGNING_CLIENT_ID). If Inventi switches on signing for the tenant, held payments can only be cancelled and refunded, because Finventi signs payments made through its API only through its API.');

            return;
        }

        if ($id === '' || $secret === '') {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi.signing', self::FAIL, 'Finventi signing needs both SEPA_FINVENTI_SIGNING_CLIENT_ID and SEPA_FINVENTI_SIGNING_CLIENT_SECRET, or neither.');

            return;
        }

        if ($id === ($this->configString('sepa.finventi.client_id') ?: 'api-sepa-gateway-client')) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi.signing', self::FAIL, 'SEPA_FINVENTI_SIGNING_CLIENT_ID must name a different API client from SEPA_FINVENTI_CLIENT_ID, because Finventi refuses a signature by the client that created the payment.');

            return;
        }

        $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi.signing', self::PASS, 'Finventi payments held for a signature are signed by a separate client after an admin approves each one.');
    }

    /**
     * Registering our SEPA IBANs with Finventi's Accounts API. It only works
     * with SEPA on the Finventi transport.
     */
    private function checkFinventiAccounts(): void
    {
        if (! (bool) config('sepa.finventi.register_accounts', false)) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi.accounts', self::SKIP, 'SEPA IBANs are not registered with Finventi (SEPA_FINVENTI_REGISTER_ACCOUNTS=false).');

            return;
        }

        if (! (bool) config('sepa.enabled', false) || $this->configString('sepa.transport') !== 'finventi') {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi.accounts', self::FAIL, 'SEPA_FINVENTI_REGISTER_ACCOUNTS=true needs SEPA_ENABLED=true with SEPA_TRANSPORT=finventi; otherwise nothing is registered.');

            return;
        }

        $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi.accounts', self::PASS, 'New SEPA IBANs are registered with Finventi. Finventi charges for accounts beyond its free three.');
    }

    /**
     * The Finventi credentials of the payment client that are not set.
     *
     * @return list<string>
     */
    private function finventiMissing(): array
    {
        return array_values(array_filter([
            $this->configString('sepa.finventi.tenant_id') === '' ? 'SEPA_FINVENTI_TENANT_ID' : null,
            $this->configString('sepa.finventi.client_secret') === '' ? 'SEPA_FINVENTI_CLIENT_SECRET' : null,
        ]));
    }

    /**
     * The Finventi credentials of the payee check client that are not set.
     * The name check and the payee check list both log in with them.
     *
     * @return list<string>
     */
    private function finventiVopMissing(): array
    {
        return array_values(array_filter([
            $this->configString('sepa.finventi.tenant_id') === '' ? 'SEPA_FINVENTI_TENANT_ID' : null,
            $this->configString('sepa.finventi.vop.client_secret') === '' ? 'SEPA_FINVENTI_VOP_CLIENT_SECRET' : null,
        ]));
    }

    /**
     * The Finventi payee check sandbox: its environment name, or an address
     * of its auth server or of the payee check service.
     */
    private function finventiVopUsesSandbox(): bool
    {
        return $this->configString('sepa.finventi.environment') !== 'production'
            || str_contains($this->configString('sepa.finventi.auth_url'), 'sandbox')
            || str_contains($this->configString('sepa.finventi.vop.api_url'), 'sandbox');
    }

    /**
     * Our customers' IBANs and names on Finventi's payee check list. It needs
     * SEPA on and the payee check client, and real names never go to the
     * sandbox from production.
     */
    private function checkFinventiVopDirectory(): void
    {
        if (! (bool) config('sepa.finventi.vop.directory', false)) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi.vop_directory', self::SKIP, 'Our customers are not on the Finventi payee check list (SEPA_FINVENTI_VOP_DIRECTORY=false).');

            return;
        }

        if (! (bool) config('sepa.enabled', false)) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi.vop_directory', self::FAIL, 'SEPA_FINVENTI_VOP_DIRECTORY=true needs SEPA_ENABLED=true; otherwise nothing is sent.');

            return;
        }

        $missing = $this->finventiVopMissing();
        if ($missing !== []) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi.vop_directory', self::FAIL, 'SEPA_FINVENTI_VOP_DIRECTORY=true is set, but these are missing: ' . implode(', ', $missing) . '.');

            return;
        }

        if ($this->laravel->environment('production') && $this->finventiVopUsesSandbox()) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi.vop_directory', self::FAIL, 'SEPA_FINVENTI_VOP_DIRECTORY=true points at the Finventi sandbox, which would receive our customers\' real names and IBANs. Set SEPA_FINVENTI_ENVIRONMENT=production with the production SEPA_FINVENTI_AUTH_URL and SEPA_FINVENTI_VOP_API_URL.');

            return;
        }

        $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi.vop_directory', self::PASS, 'Our customers\' IBANs and names are sent to the Finventi payee check list every fifteen minutes.');
    }

    /**
     * The other Finventi rails (SEPA Direct Debit, SWIFT, T2): each one that
     * is on needs the Finventi transport and its own settings.
     */
    private function checkFinventiRails(): void
    {
        $on = FinventiRails::switchedOn();
        if ($on === []) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi_rails', self::SKIP, 'No other Finventi rail is on.');

            return;
        }

        $problems = FinventiRails::problems();
        if ($problems !== []) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi_rails', self::FAIL, 'These Finventi rails are on: ' . implode(', ', $on) . '. Their settings need fixing: ' . implode('; ', $problems) . '.');

            return;
        }

        $this->add(self::CATEGORY_CONDITIONAL, 'sepa.finventi_rails', self::PASS, 'These Finventi rails are on: ' . implode(', ', $on) . '.');
    }

    /**
     * The Finventi sandbox: its environment name, or an address of its
     * sandbox hosts.
     */
    private function finventiUsesSandbox(): bool
    {
        return $this->configString('sepa.finventi.environment') !== 'production'
            || str_contains($this->configString('sepa.finventi.auth_url'), 'sandbox')
            || str_contains($this->configString('sepa.finventi.api_url'), 'sandbox');
    }

    /**
     * A new customer hit and the report deadlines page the on-call person
     * (legal review of 2026-12-18, point S7). Without the address, the page
     * reaches only the critical log.
     */
    private function checkSepaOnCall(): void
    {
        if (! (bool) config('sepa.enabled', false)) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.on_call', self::SKIP, 'SEPA payments are off (SEPA_ENABLED=false).');

            return;
        }

        if ($this->configString('sepa.on_call.email') !== '') {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.on_call', self::PASS, 'A new sanctions hit and the report deadlines page the on-call address.');

            return;
        }

        $this->add(self::CATEGORY_CONDITIONAL, 'sepa.on_call', self::WARN, 'SEPA_ON_CALL_EMAIL is empty, so a new sanctions hit and a report deadline reach only the critical log. Set it to the address that your paging tool turns into an alert.');
    }

    /**
     * Releasing frozen money, sending a held payment and clearing a customer
     * hit need a second administrator (legal review of 2026-12-18, point M8).
     */
    private function checkSepaFourEyes(): void
    {
        if (! (bool) config('sepa.enabled', false)) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.four_eyes', self::SKIP, 'SEPA payments are off (SEPA_ENABLED=false).');

            return;
        }

        if ((bool) config('sepa.four_eyes_required', true)) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.four_eyes', self::PASS, 'Releasing frozen SEPA money, sending a held payment and clearing a customer hit need a second approval.');

            return;
        }

        $this->add(
            self::CATEGORY_CONDITIONAL,
            'sepa.four_eyes',
            $this->laravel->environment('production') ? self::FAIL : self::WARN,
            'SEPA_FOUR_EYES_REQUIRED=false lets one administrator release frozen money, send a held payment and clear a customer hit alone. Remove it.',
        );
    }

    /**
     * SEPA only for customers with a completed identity check, so that
     * sanctions screening sees verified names and birth dates (legal review
     * of 2026-12-18).
     */
    private function checkSepaIdentity(): void
    {
        if (! (bool) config('sepa.enabled', false)) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.identity', self::SKIP, 'SEPA payments are off (SEPA_ENABLED=false).');

            return;
        }

        if ((bool) config('sepa.identity_check_required', true)) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.identity', self::PASS, 'SEPA is open only to customers with a completed identity check.');

            return;
        }

        $this->add(
            self::CATEGORY_CONDITIONAL,
            'sepa.identity',
            $this->laravel->environment('production') ? self::FAIL : self::WARN,
            'SEPA_REQUIRE_IDENTITY_CHECK=false lets customers without a completed identity check use SEPA, so screening sees only the name they chose. Remove it.',
        );
    }

    /**
     * The payee name check and the sanctions screening of SEPA payments. The
     * built-in simulated ones check nobody for real, so production needs a
     * real provider for each; a provider name with nothing installed under
     * it would stop every payment.
     */
    private function checkSepaProviders(): void
    {
        $checks = [
            'sepa.vop' => [
                'key'      => 'sepa.vop.provider',
                'env'      => 'SEPA_VOP_PROVIDER',
                'contract' => PayeeVerifier::class,
                'what'     => 'payee name check',
            ],
            'sepa.screening' => [
                'key'      => 'sepa.screening.provider',
                'env'      => 'SEPA_SCREENING_PROVIDER',
                'contract' => SepaScreening::class,
                'what'     => 'sanctions screening',
            ],
        ];

        foreach ($checks as $name => $check) {
            if (! (bool) config('sepa.enabled', false)) {
                $this->add(self::CATEGORY_CONDITIONAL, $name, self::SKIP, 'SEPA payments are off (SEPA_ENABLED=false).');

                continue;
            }

            $provider = $this->configString($check['key']);
            if ($provider === 'simulated' && $this->laravel->environment('production')) {
                $this->add(self::CATEGORY_CONDITIONAL, $name, self::FAIL, "{$check['env']}=simulated checks nobody for real and must not run in production. Install a real {$check['what']} provider, or set SEPA_ENABLED=false.");

                continue;
            }

            try {
                $this->laravel->make($check['contract']);
            } catch (Throwable) {
                $this->add(self::CATEGORY_CONDITIONAL, $name, self::FAIL, "{$check['env']}={$provider} names no installed {$check['what']} provider, so every SEPA payment would stop.");

                continue;
            }

            // The Finventi payee name check sends real names and IBANs to
            // Finventi's separate payee check service, whatever transport
            // moves the money, so it needs its own client and production hosts.
            if ($name === 'sepa.vop' && $provider === 'finventi') {
                $missing = $this->finventiVopMissing();
                if ($missing !== []) {
                    $this->add(self::CATEGORY_CONDITIONAL, $name, self::FAIL, 'SEPA_VOP_PROVIDER=finventi is set, but these are missing: ' . implode(', ', $missing) . '.');

                    continue;
                }
                if ($this->laravel->environment('production') && $this->finventiVopUsesSandbox()) {
                    $this->add(self::CATEGORY_CONDITIONAL, $name, self::FAIL, 'SEPA_VOP_PROVIDER=finventi points at the Finventi sandbox, which would receive real names and IBANs. Set SEPA_FINVENTI_ENVIRONMENT=production with the production SEPA_FINVENTI_AUTH_URL and SEPA_FINVENTI_VOP_API_URL.');

                    continue;
                }
            }

            if ($name === 'sepa.screening' && $provider === 'eu') {
                $this->checkEuSanctionsList();

                continue;
            }

            $this->add(self::CATEGORY_CONDITIONAL, $name, self::PASS, $provider === 'simulated'
                ? "The {$check['what']} is simulated. That is fine for the demo, never for production."
                : "The {$check['what']} uses the {$provider} provider.");
        }
    }

    /**
     * SEPA_SCREENING_PROVIDER=eu needs every configured list imported and
     * recently checked: without one, screening answers "unavailable" and
     * every payment stops. Production needs the three official lists (legal
     * review of 2026-12-18, point M5); the OpenSanctions data is optional, and
     * needs its delivery token when chosen.
     */
    private function checkEuSanctionsList(): void
    {
        $configured = SanctionsListSources::configured();
        $unknown = array_values(array_diff($configured, array_keys(SanctionsListSources::LISTS)));
        if ($unknown !== []) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.screening', self::FAIL, 'SEPA_SANCTIONS_LISTS names a list that does not exist: ' . implode(', ', $unknown) . '. The lists are eu, un, lt and os. Every SEPA payment stops until this is fixed.');

            return;
        }

        $problems = [];
        $summaries = [];
        foreach ($configured as $name) {
            $title = SanctionsListSources::LISTS[$name]['title'];
            $command = 'php artisan sepa:sanctions-import' . ($name === 'eu' ? '' : ' --list=' . $name);
            $list = SepaSanctionsList::active(SanctionsListSources::LISTS[$name]['source']);
            if ($list === null) {
                $problems[] = 'No ' . $title . ' has been imported yet, so every SEPA payment stops. Run ' . $command . '.';

                continue;
            }
            $maxAge = SanctionsListSources::maxAgeHours($name);
            $checked = $list->checked_at;
            if ($checked === null || $checked->lt(now()->subHours($maxAge))) {
                $problems[] = sprintf(
                    'The %s was last checked %s, more than %d hours ago, so every SEPA payment stops. Check the scheduled %s.',
                    $title,
                    $checked?->toDateTimeString() ?? 'never',
                    $maxAge,
                    $command,
                );

                continue;
            }
            $summaries[] = sprintf(
                'the %s generated %s with %d subjects, last checked %s',
                $title,
                $list->generated_at?->toDateString() ?? 'at an unknown date',
                $list->entity_count,
                $checked->toDateTimeString(),
            );
        }

        if ($configured === []) {
            $problems[] = 'SEPA_SANCTIONS_LISTS names no list, so every SEPA payment stops. Set it to eu,un,lt.';
        }
        if (in_array('os', $configured, true) && $this->configString('sepa.screening.os.token') === '') {
            $problems[] = 'SEPA_SANCTIONS_LISTS names os, but SEPA_OPENSANCTIONS_TOKEN is empty. The OpenSanctions data is licensed and is downloaded only with the data delivery token, so the list goes out of date and every SEPA payment stops.';
        }
        if ($problems !== []) {
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.screening', self::FAIL, implode(' ', $problems));

            return;
        }

        $summary = 'The sanctions screening uses ' . implode('; ', $summaries) . '.';
        $left = array_values(array_diff(SanctionsListSources::required(), $configured));
        if ($left !== []) {
            $text = 'SEPA_SANCTIONS_LISTS leaves out ' . implode(', ', $left) . '. The legal review of 18 December 2026 requires the European Union, United Nations and Financial Crime Investigation Service lists. ' . $summary;
            $this->add(self::CATEGORY_CONDITIONAL, 'sepa.screening', $this->laravel->environment('production') ? self::FAIL : self::WARN, $text);

            return;
        }

        $this->add(self::CATEGORY_CONDITIONAL, 'sepa.screening', self::PASS, $summary);
    }

    private function checkPrivacyProviders(): void
    {
        $zk = $this->configString('privacy.zk.provider');
        $merkle = $this->configString('privacy.merkle.provider');

        if ($zk === 'railgun' || $merkle === 'railgun') {
            $this->add(self::CATEGORY_CONDITIONAL, 'privacy.railgun.providers', self::FAIL, sprintf(
                'ZK_PROVIDER=%s and MERKLE_PROVIDER=%s. The server-side RAILGUN provider was removed, so the value railgun now falls back to the demo services. Set both to demo. RAILGUN privacy runs on the device through engine-config.',
                $zk !== '' ? $zk : 'demo',
                $merkle !== '' ? $merkle : 'demo',
            ));

            return;
        }

        $this->add(self::CATEGORY_CONDITIONAL, 'privacy.railgun.providers', self::SKIP, sprintf(
            'Privacy stack in demo mode (ZK_PROVIDER=%s, MERKLE_PROVIDER=%s). RAILGUN privacy runs on the device.',
            $zk !== '' ? $zk : 'demo',
            $merkle !== '' ? $merkle : 'demo',
        ));
    }

    /**
     * Backup destination sanity. Cheap config checks only: the nightly
     * `backup:run` job (routes/console.php) writes to the disks in
     * backup.backup.destination.disks. Backups must live on another server,
     * so in production (or with --strict) these FAIL the gate: no disk off
     * the box (every disk uses the local driver), an off-server disk without
     * its bucket or credentials, or no archive password (the dump would
     * leave the box unencrypted). Outside production they WARN. An empty or
     * undefined disk always WARNs. No live storage call: that is the
     * restore drill.
     */
    private function checkBackupDestination(): void
    {
        $disks = config('backup.backup.destination.disks');

        if (! is_array($disks) || $disks === []) {
            $this->add(self::CATEGORY_CONDITIONAL, 'backup.destination', self::WARN, 'No backup destination disk configured (backup.backup.destination.disks is empty) — the nightly backup:run job has nowhere to write. Set BACKUP_DISK.');

            return;
        }

        $undefined = [];
        $offServer = [];

        foreach ($disks as $disk) {
            $definition = is_string($disk) && $disk !== '' ? config('filesystems.disks.' . $disk) : null;

            if (! is_array($definition)) {
                $undefined[] = is_string($disk) ? $disk : gettype($disk);

                continue;
            }

            if (($definition['driver'] ?? null) !== 'local') {
                $offServer[(string) $disk] = $definition;
            }
        }

        if ($undefined !== []) {
            $this->add(self::CATEGORY_CONDITIONAL, 'backup.destination', self::WARN, sprintf(
                'Backup destination disk(s) %s not defined in config/filesystems.php — the nightly backup:run job will fail at 01:30 UTC.',
                implode(', ', $undefined),
            ));

            return;
        }

        $blocking = ($this->laravel->environment('production') || (bool) $this->option('strict'))
            ? self::FAIL
            : self::WARN;

        if ($offServer === []) {
            $this->add(self::CATEGORY_CONDITIONAL, 'backup.destination', $blocking, 'Backup destination is the local disk only — database dumps never leave the server. Set BACKUP_DISK=backups with its BACKUP_S3_* credentials in production and run one restore drill.');

            return;
        }

        $missing = [];

        foreach ($offServer as $name => $definition) {
            if (($definition['driver'] ?? null) !== 's3') {
                continue;
            }

            foreach (['bucket', 'key', 'secret'] as $field) {
                $value = $definition[$field] ?? null;

                if (! is_string($value) || trim($value) === '') {
                    $missing[] = "{$name}.{$field}";
                }
            }
        }

        if ($missing !== []) {
            $this->add(self::CATEGORY_CONDITIONAL, 'backup.destination', $blocking, sprintf(
                'Off-server backup disk is missing %s — the nightly upload would fail and the dump would stay nowhere. Fill in the BACKUP_S3_* values.',
                implode(', ', $missing),
            ));

            return;
        }

        $password = config('backup.backup.password');

        if (! is_string($password) || trim($password) === '') {
            $this->add(self::CATEGORY_CONDITIONAL, 'backup.destination', $blocking, 'BACKUP_ARCHIVE_PASSWORD is empty — database dumps would leave the server unencrypted. Set a long random password and keep a copy outside the server, or the backups cannot be restored.');

            return;
        }

        $this->add(self::CATEGORY_CONDITIONAL, 'backup.destination', self::PASS, sprintf(
            'Nightly backup (database and stored files) is encrypted and written off the server to disk(s): %s.',
            implode(', ', array_keys($offServer)),
        ));
    }

    // ── Category: files ──────────────────────────────────────────────────

    private function checkFiles(): void
    {
        $path = $this->configString('subscription.iap.apple.root_ca_path');

        if ($path === '') {
            $this->add(self::CATEGORY_FILES, 'subscription.iap.apple.root_ca', self::SKIP, 'subscription.iap.apple.root_ca_path is empty — Apple IAP not configured.');

            return;
        }

        if (! is_file($path)) {
            $this->add(self::CATEGORY_FILES, 'subscription.iap.apple.root_ca', self::FAIL, sprintf(
                'Apple Root CA missing at %s — Apple JWS chain validation fails on every IAP receipt and store notification.',
                $path,
            ));

            return;
        }

        $actual = hash_file('sha256', $path);

        if ($actual === false) {
            $this->add(self::CATEGORY_FILES, 'subscription.iap.apple.root_ca', self::FAIL, sprintf('Could not read %s to compute its sha256 fingerprint.', $path));

            return;
        }

        $pinned = $this->pinnedAppleFingerprints();

        if ($pinned === []) {
            $this->add(self::CATEGORY_FILES, 'subscription.iap.apple.root_ca', self::FAIL, 'subscription.iap.apple.root_ca_fingerprints is empty — nothing to pin the Apple root certificate against.');

            return;
        }

        if (! in_array(strtolower($actual), $pinned, true)) {
            $this->add(self::CATEGORY_FILES, 'subscription.iap.apple.root_ca', self::FAIL, sprintf(
                'sha256(%s) = %s does not match any pinned fingerprint (%s) — the bundled certificate was replaced or corrupted.',
                $path,
                $actual,
                implode(', ', $pinned),
            ));

            return;
        }

        $this->add(self::CATEGORY_FILES, 'subscription.iap.apple.root_ca', self::PASS, 'Bundled Apple Root CA matches the pinned sha256 fingerprint.');
    }

    /**
     * Pinned Apple root fingerprints, lowercased with colon separators removed.
     *
     * @return list<string>
     */
    private function pinnedAppleFingerprints(): array
    {
        $configured = config('subscription.iap.apple.root_ca_fingerprints');

        if (! is_array($configured)) {
            return [];
        }

        $normalized = [];

        foreach ($configured as $fingerprint) {
            if (! is_string($fingerprint)) {
                continue;
            }

            $fingerprint = strtolower(str_replace(':', '', trim($fingerprint)));

            if ($fingerprint !== '') {
                $normalized[] = $fingerprint;
            }
        }

        return $normalized;
    }

    // ── Category: switches ───────────────────────────────────────────────

    /**
     * Production switches. WARN while a switch is on, or while its env var
     * is not set explicitly (ACKNOWLEDGED_SWITCHES FAIL in production while
     * on and not acknowledged); product switches FAIL only while unset. Checked for every APP_ENV except local, testing and demo (which
     * run with these on), or with --strict; SKIP otherwise.
     */
    private function checkProductionSwitches(): void
    {
        // The switches default to on only in local, testing and demo; every
        // other environment gets the production defaults, so it is checked.
        $applies = (bool) $this->option('strict') || ! $this->laravel->environment(['local', 'testing', 'demo']);
        $skipped = 'Not checked for APP_ENV=local, testing or demo (pass --strict to check).';

        foreach (self::PRODUCTION_SWITCHES as $configKey => [$envName, $whenOn]) {
            if (! $applies) {
                $this->add(self::CATEGORY_SWITCHES, $configKey, self::SKIP, $skipped);

                continue;
            }

            $this->checkSwitch($configKey, $envName, config($configKey), $whenOn);
        }

        foreach (self::PRODUCT_SWITCHES as $configKey => [$envName, $whenOn, $whenOff, $explicitKey]) {
            if (! $applies) {
                $this->add(self::CATEGORY_SWITCHES, $configKey, self::SKIP, $skipped);

                continue;
            }

            $explicit = $this->envIsSet($envName) ?? (bool) config($explicitKey, false);

            $this->checkProductSwitch($configKey, $envName, (bool) config($configKey), $explicit, $whenOn, $whenOff);
        }

        $tools = config('mcp.tools');
        $tools = is_array($tools) ? $tools : [];

        foreach (self::MCP_MONEY_TOOLS as $tool => [$envName, $whenOn]) {
            $name = 'mcp.tools.' . $tool;

            if (! $applies) {
                $this->add(self::CATEGORY_SWITCHES, $name, self::SKIP, $skipped);

                continue;
            }

            $entry = $tools[$tool] ?? null;
            $enabled = is_array($entry) ? ($entry['enabled'] ?? null) : null;
            $requires = is_array($entry) ? ($entry['requires_config'] ?? null) : null;

            if ((bool) $enabled && is_string($requires) && $requires !== '' && ! (bool) config($requires)) {
                $this->add(self::CATEGORY_SWITCHES, $name, self::WARN, sprintf(
                    '%s is ON, but the tool stays unavailable while %s is off. Env templates of v7.16.0 and earlier set it to true, and an explicit value overrides the production-off default. Set %s=false.',
                    $envName,
                    $requires,
                    $envName,
                ));

                continue;
            }

            $this->checkSwitch($name, $envName, $enabled, $whenOn, ' Env templates of v7.16.0 and earlier set it to true, and an explicit value overrides the production-off default.');
        }
    }

    /**
     * While password sign-in is off, admins sign in with the email code on
     * /login and the admin panel uses that web session. FAIL when that
     * cannot work: the web email-code login is off, or an admin has
     * confirmed two-factor authentication and no Privy identity (the email
     * code never links such an account, see PrivyAccountLinker).
     */
    private function checkAdminSignIn(): void
    {
        $name = 'auth.admin_sign_in';

        if (! (bool) $this->option('strict') && $this->laravel->environment(['local', 'testing', 'demo'])) {
            $this->add(self::CATEGORY_SWITCHES, $name, self::SKIP, 'Not checked for APP_ENV=local, testing or demo (pass --strict to check).');

            return;
        }

        if ((bool) config('auth.password_login_enabled')) {
            $this->add(self::CATEGORY_SWITCHES, $name, self::SKIP, 'Password sign-in is on, so admins can still use the admin panel login form.');

            return;
        }

        if (! (bool) config('privy.web_login_enabled')) {
            $this->add(self::CATEGORY_SWITCHES, $name, self::FAIL, 'AUTH_PASSWORD_LOGIN_ENABLED is off and MCP_WEB_PRIVY_LOGIN is off, so nobody can sign in on the web, admins included. Set MCP_WEB_PRIVY_LOGIN=true, or AUTH_PASSWORD_LOGIN_ENABLED=true.');

            return;
        }

        try {
            $lockedOut = User::query()
                ->whereRelation('roles', 'name', UserRoles::ADMIN->value)
                ->whereNotNull('two_factor_confirmed_at')
                ->where(static fn ($query) => $query->whereNull('privy_user_id')->orWhere('privy_user_id', ''))
                ->orderBy('id')
                ->pluck('id')
                ->all();
        } catch (Throwable $e) {
            $this->add(self::CATEGORY_SWITCHES, $name, self::WARN, 'Could not check the admin accounts: ' . $e->getMessage());

            return;
        }

        if ($lockedOut !== []) {
            $this->add(self::CATEGORY_SWITCHES, $name, self::FAIL, sprintf(
                'AUTH_PASSWORD_LOGIN_ENABLED is off, but %d admin account(s) (user id %s) have two-factor authentication turned on and are not linked to Privy yet, so the email code cannot sign them in. Set AUTH_PASSWORD_LOGIN_ENABLED=true for now. Each of these admins turns off two-factor authentication in their profile and then signs in once with the email code, which links the account.',
                count($lockedOut),
                implode(', ', $lockedOut),
            ));

            return;
        }

        $this->add(self::CATEGORY_SWITCHES, $name, self::PASS, 'Password sign-in is off. Admins sign in with the email code on /login, and the admin panel uses that session.');
    }

    private function checkSwitch(string $name, string $envName, mixed $value, string $whenOn, string $whenOnNote = ''): void
    {
        if ($value === null) {
            $this->add(self::CATEGORY_SWITCHES, $name, self::WARN, sprintf('%s is not configured (%s unset). Set %s=false explicitly unless %s is intended.', $name, $envName, $envName, $whenOn));

            return;
        }

        if ((bool) $value) {
            [$ackKey, $ackEnv] = self::ACKNOWLEDGED_SWITCHES[$name] ?? [null, null];

            if ($ackKey !== null && $this->laravel->environment('production') && config($ackKey) !== true) {
                $this->add(self::CATEGORY_SWITCHES, $name, self::FAIL, sprintf('%s is ON in production: %s. Set %s=false, or set %s=true to confirm that this is intended.', $envName, $whenOn, $envName, $ackEnv));

                return;
            }

            $this->add(self::CATEGORY_SWITCHES, $name, self::WARN, sprintf('%s is ON: %s. Set %s=false unless this is intended.%s', $envName, $whenOn, $envName, $whenOnNote));

            return;
        }

        $explicit = $this->envIsSet($envName);

        if ($explicit === false) {
            $this->add(self::CATEGORY_SWITCHES, $name, self::WARN, sprintf('%s is not set — it resolves to off (secure default). Set %s=false (or true) explicitly so the deployed value is visible.', $envName, $envName));

            return;
        }

        $this->add(self::CATEGORY_SWITCHES, $name, self::PASS, $explicit === null
            ? sprintf('%s resolves to off (config is cached; explicit setting not checked).', $envName)
            : sprintf('%s=false.', $envName));
    }

    /**
     * A product switch must be set explicitly: either value passes, unset
     * FAILs (it would silently resolve to the secure default, off). With a
     * cached config, whether it was set comes from the config itself.
     */
    private function checkProductSwitch(string $name, string $envName, bool $value, bool $explicit, string $whenOn, string $whenOff): void
    {
        if (! $explicit) {
            $this->add(self::CATEGORY_SWITCHES, $name, self::FAIL, sprintf('%s is not set, so it resolves to off: %s. Set %s=true or %s=false explicitly.', $envName, $whenOff, $envName, $envName));

            return;
        }

        $effect = ucfirst($value ? $whenOn : $whenOff) . '.';

        $this->add(self::CATEGORY_SWITCHES, $name, self::PASS, sprintf('%s=%s. %s', $envName, $value ? 'true' : 'false', $effect));
    }

    /**
     * Whether the env var is set explicitly, or null when that cannot be told
     * (with a cached config the .env file is not loaded).
     */
    private function envIsSet(string $name): ?bool
    {
        if ($this->laravel instanceof Application && $this->laravel->configurationIsCached()) {
            return null;
        }

        return Env::get($name) !== null;
    }

    // ── Plumbing ─────────────────────────────────────────────────────────

    private function requireNonEmpty(string $category, string $configKey, string $failDetail): void
    {
        if ($this->configString($configKey) === '') {
            $this->add($category, $configKey, self::FAIL, $failDetail);

            return;
        }

        $this->add($category, $configKey, self::PASS);
    }

    private function requireFalse(string $category, string $configKey, string $failDetail): void
    {
        if ((bool) config($configKey, false)) {
            $this->add($category, $configKey, self::FAIL, $failDetail);

            return;
        }

        $this->add($category, $configKey, self::PASS);
    }

    private function configString(string $key): string
    {
        $value = config($key);

        if (is_string($value)) {
            return trim($value);
        }

        if (is_int($value) || is_float($value)) {
            return trim((string) $value);
        }

        return '';
    }

    private function environmentName(): string
    {
        $environment = $this->laravel->environment();

        return is_string($environment) ? $environment : 'unknown';
    }

    private function add(string $category, string $name, string $result, string $detail = ''): void
    {
        $this->checks[] = [
            'name'     => $name,
            'category' => $category,
            'result'   => $result,
            'detail'   => $detail,
        ];
    }

    /**
     * @param list<array{name: string, category: string, result: string, detail: string}> $failed
     */
    private function renderHuman(array $failed, bool $blocking): void
    {
        $counts = [self::PASS => 0, self::FAIL => 0, self::WARN => 0, self::SKIP => 0];

        foreach ($this->checks as $check) {
            $counts[$check['result']]++;

            $line = sprintf('[%s] %-12s %s', $check['result'], $check['category'], $check['name']);

            if ($check['detail'] !== '') {
                $line .= ' — ' . $check['detail'];
            }

            if ($check['result'] === self::FAIL) {
                $this->error($line);
            } elseif ($check['result'] === self::WARN) {
                $this->warn($line);
            } else {
                $this->line($line);
            }
        }

        $this->newLine();
        $this->line(sprintf(
            '%d passed, %d failed, %d warnings, %d skipped.',
            $counts[self::PASS],
            $counts[self::FAIL],
            $counts[self::WARN],
            $counts[self::SKIP],
        ));

        if ($blocking) {
            $this->error('ops:verify-env FAILED — deploy blocked. Fix the FAIL results above before shipping.');
        } elseif ($failed !== []) {
            $this->warn(sprintf(
                '%d FAIL result(s) present but non-blocking in the "%s" environment — pass --strict to block.',
                count($failed),
                $this->environmentName(),
            ));
        } else {
            $this->info('ops:verify-env: all preflight checks passed.');
        }
    }
}
