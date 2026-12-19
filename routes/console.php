<?php

use App\Domain\Monitoring\Operations\OperationsMarks;
use App\Infrastructure\Domain\DomainManager;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

/*
|--------------------------------------------------------------------------
| Demo / showcase domain jobs
|--------------------------------------------------------------------------
|
| The blocks below belong to demo/showcase domains (GCU governance voting,
| baskets, CGO investments, exchange liquidity pools). They are gated on the
| same MODULES_DISABLED flag that skips the domains' API routes (see
| config/modules.php), mirroring the demo:cleanup environment gate further
| down. Deployments that leave MODULES_DISABLED empty (the FinAegis demo)
| keep the current behaviour; mobile-wallet production (Zelta) disables the
| domains and the jobs stop being scheduled.
|
*/

// Demo domain (Governance): GCU voting poll creation. Skipped when the
// Governance module is disabled via MODULES_DISABLED.
if (! DomainManager::isDisabledByConfig('Governance')) {
    // Schedule monthly GCU voting poll creation
    // Runs on the 20th of each month at midnight
    Schedule::command('voting:setup')
        ->monthlyOn(20, '00:00')
        ->description('Create next month\'s GCU voting poll')
        ->appendOutputTo(storage_path('logs/gcu-voting-setup.log'));
}

// Demo domain (Basket): GCU basket rebalancing + valuation. Skipped when the
// Basket module is disabled via MODULES_DISABLED.
if (! DomainManager::isDisabledByConfig('Basket')) {
    // Schedule monthly basket rebalancing
    // Runs on the 1st of each month at 00:05 (5 minutes after midnight)
    Schedule::command('baskets:rebalance')
        ->monthlyOn(1, '00:05')
        ->description('Rebalance dynamic baskets including GCU')
        ->appendOutputTo(storage_path('logs/basket-rebalancing.log'));

    // Schedule hourly basket value calculations for performance tracking
    Schedule::call(function () {
        $service = app(App\Domain\Basket\Services\BasketValueCalculationService::class);
        $service->calculateAllBasketValues();
    })->hourly()
        ->description('Calculate and store basket values for performance tracking');
}

// Regulatory reporting
Schedule::command('compliance:generate-reports --type=ctr')
    ->dailyAt('01:00')
    ->description('Generate daily Currency Transaction Report')
    ->appendOutputTo(storage_path('logs/regulatory-ctr.log'));

Schedule::command('compliance:generate-reports --type=kyc')
    ->dailyAt('02:00')
    ->description('Generate daily KYC compliance report')
    ->appendOutputTo(storage_path('logs/regulatory-kyc.log'));

Schedule::command('compliance:generate-reports --type=sar')
    ->weeklyOn(1, '03:00') // Monday at 3 AM
    ->description('Generate weekly Suspicious Activity Report candidates')
    ->appendOutputTo(storage_path('logs/regulatory-sar.log'));

Schedule::command('compliance:generate-reports --type=summary')
    ->monthlyOn(1, '04:00') // 1st of month at 4 AM
    ->description('Generate monthly compliance summary')
    ->appendOutputTo(storage_path('logs/regulatory-summary.log'));

// Bank Health Monitoring
Schedule::command('banks:monitor-health --interval=60')
    ->everyFiveMinutes()
    ->description('Monitor bank connector health status')
    ->appendOutputTo(storage_path('logs/bank-health-monitor.log'))
    ->withoutOverlapping()
    ->onFailure(function () {
        // Alert operations team on monitoring failure
        Log::critical('Bank health monitoring failed to run');
    });

// Custodian Balance Synchronization
Schedule::command('custodian:sync-balances')
    ->everyThirtyMinutes()
    ->description('Synchronize balances with external custodians')
    ->appendOutputTo(storage_path('logs/custodian-sync.log'))
    ->withoutOverlapping();

// Bank Health Alert Checks
Schedule::command('banks:check-alerts')
    ->everyTenMinutes()
    ->description('Check bank health and send alerts if necessary')
    ->appendOutputTo(storage_path('logs/bank-alerts.log'))
    ->withoutOverlapping()
    ->onFailure(function () {
        Log::critical('Bank health alert check failed to run');
    });

// Daily Balance Reconciliation
Schedule::command('reconciliation:daily')
    ->dailyAt('02:00')
    ->description('Perform daily balance reconciliation')
    ->appendOutputTo(storage_path('logs/daily-reconciliation.log'))
    ->withoutOverlapping()
    ->onFailure(function () {
        Log::critical('Daily reconciliation failed to run');
    });

// Demo domain (Basket): performance metrics for showcase baskets. Skipped
// when the Basket module is disabled via MODULES_DISABLED.
if (! DomainManager::isDisabledByConfig('Basket')) {
    // Basket Performance Calculation
    Schedule::command('basket:calculate-performance')
        ->hourly()
        ->description('Calculate hourly performance metrics for all baskets')
        ->appendOutputTo(storage_path('logs/basket-performance.log'))
        ->withoutOverlapping();

    // Daily basket performance summary
    Schedule::command('basket:calculate-performance --period=day')
        ->dailyAt('00:30')
        ->description('Calculate daily performance metrics for all baskets')
        ->appendOutputTo(storage_path('logs/basket-performance-daily.log'));
}

// System Health Monitoring
// Run less frequently to avoid memory issues in CI
Schedule::command('system:health-check')
    ->everyFiveMinutes()
    ->description('Perform system health checks')
    ->appendOutputTo(storage_path('logs/system-health.log'))
    ->withoutOverlapping()
    ->onFailure(function () {
        Log::critical('System health check failed to run');
    })
    ->environments(['production', 'staging']);

// Demo domain (Cgo): Continuous Growth Offering investment payment checks.
// Skipped when the Cgo module is disabled via MODULES_DISABLED.
if (! DomainManager::isDisabledByConfig('Cgo')) {
    // CGO Payment Verification
    Schedule::command('cgo:verify-payments')
        ->everyThirtyMinutes()
        ->description('Verify pending CGO investment payments')
        ->appendOutputTo(storage_path('logs/cgo-payment-verification.log'))
        ->withoutOverlapping();

    // CGO Expired Payment Handling
    Schedule::command('cgo:verify-payments --expired')
        ->everyTwoHours()
        ->description('Handle expired CGO investment payments')
        ->appendOutputTo(storage_path('logs/cgo-expired-payments.log'))
        ->withoutOverlapping();
}

// Sitemap Generation
Schedule::command('sitemap:generate')
    ->daily()
    ->description('Generate sitemap.xml and robots.txt for SEO')
    ->appendOutputTo(storage_path('logs/sitemap-generation.log'));

// Demo trading engine (Exchange domain): automated market making. The Exchange module itself stays enabled in
// mobile-wallet production (its route file also serves /exchange-rates,
// /settings, /sub-products and /status used by the mobile app), so these
// trading-only jobs are additionally gated on the trading platform toggle
// (TRADING_ENABLED, config/trading.php — defaults to off under
// APP_ENV=production and on elsewhere, so demo/showcase deployments are
// unaffected).
if (! DomainManager::isDisabledByConfig('Exchange') && config('trading.enabled')) {
    // The liquidity reward run is not scheduled: since v7.18.0 nobody can add
    // liquidity, so there is no position to reward.
    Schedule::command('liquidity:update-market-making --cancel-existing')
        ->everyFiveMinutes()
        ->description('Update automated market making orders')
        ->appendOutputTo(storage_path('logs/liquidity-market-making.log'))
        ->withoutOverlapping();
}

// Demo Data Cleanup (only runs in demo environment, unless
// DEMO_CLEANUP_ENABLED=false turns it off)
if (app()->environment('demo') && config('demo.cleanup.enabled', true)) {
    Schedule::command('demo:cleanup --days=' . config('demo.cleanup.retention_days', 1))
        ->dailyAt(config('demo.cleanup.schedule_time', '03:00'))
        ->description('Clean up old demo data')
        ->appendOutputTo(storage_path('logs/demo-cleanup.log'))
        ->withoutOverlapping();
}

// Mobile Backend Jobs
// Process scheduled mobile push notifications every minute
Schedule::job(new App\Domain\Mobile\Jobs\ProcessScheduledNotifications())
    ->everyMinute()
    ->description('Process scheduled mobile push notifications')
    ->withoutOverlapping();

// Retry failed mobile push notifications every 5 minutes
Schedule::job(new App\Domain\Mobile\Jobs\RetryFailedNotifications())
    ->everyFiveMinutes()
    ->description('Retry failed mobile push notifications')
    ->withoutOverlapping();

// Cleanup expired biometric challenges every 5 minutes
Schedule::job(new App\Domain\Mobile\Jobs\CleanupExpiredChallenges())
    ->everyFiveMinutes()
    ->description('Cleanup expired biometric authentication challenges')
    ->withoutOverlapping();

// Cleanup stale mobile devices daily at 3 AM
Schedule::job(new App\Domain\Mobile\Jobs\CleanupStaleDevices())
    ->dailyAt('03:00')
    ->description('Cleanup stale mobile devices')
    ->appendOutputTo(storage_path('logs/mobile-cleanup.log'))
    ->withoutOverlapping();

// Lepo cards - "Add to card": find deposits, move received money onto the
// card, expire unfunded top-ups (the job does nothing while
// CARD_TOPUPS_ENABLED is off)
Schedule::job(new App\Domain\CardIssuance\Jobs\AdvanceLepoTopUps())
    ->everyMinute()
    ->description('Advance Lepo card top-ups')
    ->withoutOverlapping();

// Lepo cards - "Send to wallet": pick up withdrawals left between steps, watch
// confirmed transfers until they arrive, and move a code nobody entered for
// 72 hours to an operator. Runs while CARD_WITHDRAWALS_ENABLED is off too, so
// rows past the unload always finish; rows that have not reached the unload
// are cancelled while it is off (nothing has moved for them).
Schedule::job(new App\Domain\CardIssuance\Jobs\AdvanceLepoWithdrawals())
    ->everyMinute()
    ->description('Advance Lepo card withdrawals')
    ->withoutOverlapping();

// Lepo cards - finish identity checks no webhook reported: read Lepo for
// cardholders waiting on it and, after an approval, open the funding account
// and sync the deposit addresses (does nothing while Lepo cards are off)
Schedule::command('cards:lepo-sync-onboarding')
    ->everyFiveMinutes()
    ->description('Sync waiting Lepo card applicants')
    ->withoutOverlapping();

// Cards - tell owners once when their card expires within 30 days
Schedule::command('cards:notify-expiring')
    ->dailyAt('09:00')
    ->description('Tell card owners whose card expires soon')
    ->withoutOverlapping();

// Mobile Payment - Expire stale payment intents every minute
Schedule::job(new App\Domain\MobilePayment\Jobs\ExpireStalePaymentIntents())
    ->everyMinute()
    ->description('Expire stale payment intents past their TTL')
    ->withoutOverlapping();

// Fraud Anomaly Detection Batch Scan
Schedule::command('fraud:scan-anomalies --hours=' . config('fraud.batch.lookback_hours', 24) . ' --chunk=' . config('fraud.batch.chunk_size', 100))
    ->cron(config('fraud.batch.schedule', '0 */6 * * *'))
    ->description('Batch scan recent transactions for anomaly detection')
    ->appendOutputTo(storage_path('logs/fraud-anomaly-scan.log'))
    ->withoutOverlapping()
    ->onFailure(function () {
        Log::error('Fraud anomaly batch scan failed to run');
    });

// TrustCert Certificate Management
// Check for expired certificates and send renewal reminders daily at 6 AM
Schedule::command('trustcert:check-expired')
    ->dailyAt('06:00')
    ->description('Check for expired TrustCert certificates and send renewal reminders')
    ->appendOutputTo(storage_path('logs/trustcert-expiry.log'))
    ->withoutOverlapping()
    ->onFailure(function () {
        Log::warning('TrustCert expiry check failed to run');
    });

// Scheduled batch jobs: start each pending batch once its time has come.
// Does nothing while ledger.batch_processing_enabled is off.
Schedule::command('batch:start-scheduled')
    ->everyMinute()
    ->description('Start the batch jobs whose scheduled time has come')
    ->withoutOverlapping();

// Wallet send (EVM) confirmation polling — every minute.
Schedule::job(new App\Domain\Wallet\Jobs\PollEvmWalletSendConfirmations())
    ->everyMinute()
    ->description('Poll bundler for EVM wallet-send confirmations')
    ->withoutOverlapping();

// Wallet send (Solana) confirmation polling — every minute. The Helius webhook
// is the primary path, but does not reliably deliver failed transactions; this
// job is the safety net that gives every Solana send a terminal state.
Schedule::job(new App\Domain\Wallet\Jobs\PollSolanaWalletSendConfirmations())
    ->everyMinute()
    ->description('Poll Solana RPC for Solana wallet-send confirmations')
    ->withoutOverlapping();

// Daily retention sweep for the public investor lead-capture form.
// Drops investor_inquiries rows older than 24 months. Idempotent.
Schedule::command('investor:purge-old-inquiries')
    ->dailyAt('03:00')
    ->description('Purge investor inquiries older than 24 months (GDPR retention)')
    ->appendOutputTo(storage_path('logs/investor-purge.log'));

// Daily sweep: auto-disable expired reviewer/demo accounts.
// --allow-production is appended because the scheduled job runs as the system,
// not a human operator — the production guard is only for manual invocation.
Schedule::command('account:disable-reviewer --all-expired --allow-production')
    ->dailyAt('00:10')
    ->description('Auto-disable expired review accounts')
    ->appendOutputTo(storage_path('logs/account-expiry-sweep.log'));

// Daily purge of expired Plan B idempotency rows. 24h TTL means anything
// older is irrelevant — keeping the table small lets the (user_id, key)
// composite primary key stay hot in InnoDB's buffer pool.
Schedule::command('idempotency:purge')
    ->dailyAt('02:00')
    ->description('Purge expired rows from idempotency_keys (Plan B 24h TTL)')
    ->appendOutputTo(storage_path('logs/idempotency-purge.log'))
    ->withoutOverlapping();

// Daily purge of expired trial_card_fingerprints rows (Plan B Backend-Q5).
// 12-month retry window means anything older is eligible again — drop the
// row so the gate stops carrying it. Offset from idempotency:purge to
// avoid concurrent DELETE contention.
Schedule::command('trial:purge-fingerprints')
    ->dailyAt('02:30')
    ->description('Purge trial_card_fingerprints older than 12 months (Plan B trial-abuse gate)')
    ->appendOutputTo(storage_path('logs/trial-fingerprints-purge.log'))
    ->withoutOverlapping();

// Daily purge of expired price_quotes rows (Plan B Slice 3).
// 7-day grace period: rows are deleted after expires_at + 7 days, allowing
// post-expiry forensics (chain ingestor may reference user_op_hash after a
// slow confirmation). Offset from trial:purge-fingerprints (02:30) to avoid
// concurrent DELETE contention on global-connection tables.
Schedule::command('pricing:purge-quotes')
    ->dailyAt('03:10')
    ->description('Purge expired price_quotes rows older than 7 days (Plan B Slice 3)')
    ->appendOutputTo(storage_path('logs/pricing-quotes-purge.log'))
    ->withoutOverlapping();

// Plan B Slice 4 — ProjectRevenueOutbox sweep (missing from slice 1 deploy).
// The outbox worker was deployed in slice 1 without a cron entry.
// First run will drain any pending rows accumulated since slice 1 deploy.
// Operator: monitor the first sweep and confirm rows move to 'delivered'.
// @see docs/superpowers/specs/2026-05-10-slice-4-cue-queue-design.md §15 OD-2
Schedule::job(new App\Domain\Subscription\Jobs\ProjectRevenueOutbox())
    ->everyFiveMinutes()
    ->description('Project pending revenue outbox rows into revenue_events (ADR-0002 off-chain projection)')
    ->withoutOverlapping();

// Plan B Slice 4 — Hourly: dispatch kyc_required cues for users approaching AMLD5 threshold.
// Offset to :15 to avoid the busy :00 slot. Backend-Q8 aggregate-condition cron.
Schedule::command('cue:dispatch-kyc-required')
    ->hourlyAt(15)
    ->description('Dispatch kyc_required cues for users approaching €1,000 lifetime spend (Backend-Q8 aggregate-condition cron)')
    ->appendOutputTo(storage_path('logs/cue-dispatch-kyc-required.log'))
    ->withoutOverlapping();

// Plan B Slice 4 — Daily DLQ digest email (Backend-Q8 OD-3).
// Sends a summary of cue job failures to MAIL_ADMIN_ADDRESS if >0 failures.
// Falls back to log-only if MAIL_ADMIN_ADDRESS is not configured.
Schedule::command('cue:dlq-digest')
    ->dailyAt('03:15')
    ->description('Daily email digest of cue job DLQ failures (Backend-Q8)')
    ->appendOutputTo(storage_path('logs/cue-dlq-digest.log'));

// Plan B Slice 4 — Daily recovery: reset stuck cue jobs in the database queue.
// Safety net for crashed workers; Laravel queue:work --timeout handles most cases.
Schedule::command('cue:reconcile')
    ->dailyAt('04:00')
    ->description('Reset stuck cue jobs in the database queue (Backend-Q8 recovery)')
    ->appendOutputTo(storage_path('logs/cue-reconcile.log'))
    ->withoutOverlapping();

// Hourly reconciliation: detect Helius webhook ↔ DB address drift.
// Caught silent for 27 days during the April 2026 incident — never again.
// --auto-sync runs `solana:sync` whenever drift is found, so the system
// self-heals between manual operator visits. The command then checks again
// and exits non-zero only when the drift is still there after the sync.
Schedule::command('solana:reconcile-helius --auto-sync')
    ->hourly()
    ->description('Reconcile Solana addresses between local DB and Helius webhook config')
    ->appendOutputTo(storage_path('logs/solana-reconcile-helius.log'))
    ->withoutOverlapping()
    ->onFailure(function () {
        Log::error('Solana ↔ Helius reconciliation failed or drift remains after auto-sync');
    });

// Hourly: alert when the Solana fee-payer (sponsor) account runs low on SOL.
// An empty sponsor account makes every sponsored send fail again — surface it
// loudly while there is still runway to top the account up. No-op when the
// sponsor key is unconfigured.
Schedule::command('solana:check-sponsor-balance')
    ->hourly()
    ->description('Alert when the Solana fee-payer (sponsor) account SOL balance is low')
    ->appendOutputTo(storage_path('logs/solana-sponsor-balance.log'))
    ->withoutOverlapping()
    ->onFailure(function () {
        Log::critical('Solana sponsor account balance is low or unreachable — top it up');
    });

// Plan B Slice 5 — daily purge of 24h-old pending_payment Checkout sessions.
// Verifies session status with Stripe; transitions to expired (no payment)
// or paid (delayed webhook). Cap defaults to 1000 rows/run.
Schedule::command('cards:purge-expired-deposits')
    ->dailyAt('03:30')
    ->description('Purge expired card waitlist deposit Checkout sessions (24h TTL)')
    ->appendOutputTo(storage_path('logs/cards-deposits-purge.log'))
    ->withoutOverlapping();

// Every account_balances row must equal its account event stream (the truth
// for a balance; LedgerPostingService changes both together). A row changed
// any other way is reported here as CRITICAL and the command exits 1.
Schedule::command('ledger:verify-balances')
    ->dailyAt('02:15')
    ->description('Check every account balance against its account event stream')
    ->appendOutputTo(storage_path('logs/ledger-verify-balances.log'))
    ->withoutOverlapping()
    ->onSuccess(fn () => app(OperationsMarks::class)->success('ledger'))
    ->onFailure(fn () => app(OperationsMarks::class)->failure('ledger', 'A balance differs from its account event stream, or the check did not finish.'));

// Reconcile cached FinCard account balances against FinCard (catches drift from
// a missed wallet webhook). No-op unless CARD_ISSUER=fincard.
Schedule::command('fincard:reconcile-balances')
    ->hourly()
    ->description('Reconcile FinCard account balance mirror against FinCard')
    ->appendOutputTo(storage_path('logs/fincard-reconcile.log'))
    ->withoutOverlapping();

// SEPA payee name check log: rows older than 13 months are deleted (legal
// review of 2026-12-18; the time a customer has to claim for a wrongly
// executed payment).
Schedule::command('model:prune', ['--model' => [App\Domain\Sepa\Models\SepaPayeeCheck::class]])
    ->dailyAt('03:40')
    ->description('Delete payee name check log rows older than 13 months')
    ->withoutOverlapping();

// SEPA demo: one CENTROlink simulator cycle a minute. Returns at once
// unless SEPA_ENABLED=true with SEPA_TRANSPORT=simulator (never in production).
Schedule::command('sepa:simulator-cycle')
    ->everyMinute()
    ->description('Run one CENTROlink simulator cycle (SEPA demo)')
    ->withoutOverlapping();

// SEPA Instant: a payment without a final answer after 10 seconds (plus 5
// seconds grace) becomes "unknown" and a status inquiry is sent; unknown
// payments are asked again each minute. Returns at once while SEPA is off.
Schedule::command('sepa:instant-deadlines')
    ->everyMinute()
    ->description('Ask for the status of unanswered SEPA instant payments')
    ->withoutOverlapping();

// SEPA demo: at 00:15 UTC the CENTROlink simulator sends its statement for
// the day before, and reconciliation checks it against our payments. Returns
// at once unless SEPA_ENABLED=true with SEPA_TRANSPORT=simulator.
Schedule::command('sepa:simulator-statement')
    ->dailyAt('00:15')
    ->timezone('UTC')
    ->description('Send the CENTROlink simulator statement and reconcile it (SEPA demo)')
    ->withoutOverlapping();

// SEPA screening: import the sanctions lists every hour (the European Union,
// United Nations and Financial Crime Investigation Service lists). Returns at
// once unless SEPA_ENABLED=true with SEPA_SCREENING_PROVIDER=eu. The first
// failed import of a list pages the person on call, and a list not checked
// for 25 hours stops payments (legal review of 2026-12-18, points M5 and M6).
Schedule::command('sepa:sanctions-import')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Import the sanctions lists (SEPA screening)');

// SEPA screening: the terrorism list of the Financial Crime Investigation
// Service exists only as a table on a web page, so its people are entered by
// hand. A change of the table opens a task and pages the person on call.
Schedule::command('sepa:sanctions-watch')
    ->hourlyAt(30)
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Check the sanctions list pages whose people are entered by hand');

// SEPA clearances: suspended when their list entry changed or their yearly
// review is overdue, with a case thirty days before (legal review point M7).
Schedule::command('sepa:review-clearances')
    ->dailyAt('02:15')
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Review the SEPA sanctions clearances');

// SEPA customers: every customer with a SEPA IBAN is checked against the
// sanctions list at least once a day (and after every changed EU list).
Schedule::command('sepa:screen-customers')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Check SEPA customers against the sanctions list');

// A designation entered by hand: every SEPA customer is checked against it
// within a minute (legal review of 2026-12-18, point M6). Returns at once
// unless an entry was not checked yet.
Schedule::command('sepa:screen-customers --new-designations')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Check SEPA customers against new designations entered by hand');

// SEPA through Finventi: outgoing payments without a final status after two
// minutes are looked up at Finventi, as the fallback for missed webhooks.
// Returns at once unless SEPA_ENABLED=true with SEPA_TRANSPORT=finventi.
Schedule::command('sepa:finventi-sync')
    ->everyMinute()
    ->description('Ask Finventi for the status of unanswered SEPA payments')
    ->withoutOverlapping()
    ->onOneServer();

// SEPA through Finventi: at 01:30 UTC the day before is compared with the
// payment list at Finventi, and each difference becomes an operator case.
// Returns at once unless SEPA_ENABLED=true with SEPA_TRANSPORT=finventi.
Schedule::command('sepa:finventi-reconcile')
    ->dailyAt('01:30')
    ->timezone('UTC')
    ->description('Compare yesterday\'s SEPA payments with the payment list at Finventi')
    ->withoutOverlapping()
    ->onOneServer();

// The other Finventi rails (SEPA Direct Debit, SWIFT, T2): payments that only
// reach us by webhook are listed, and lost create answers are looked up.
// Returns at once unless SEPA runs on Finventi.
Schedule::command('sepa:finventi-rails-sync')
    ->everyMinute()
    ->description('Check direct debits, SWIFT and T2 payments at Finventi')
    ->withoutOverlapping()
    ->onOneServer();

// Finventi payee check list: our SEPA IBANs and their holders' names, so that
// Finventi can answer other banks that check a name against one of our IBANs.
// Returns at once unless SEPA_ENABLED=true and SEPA_FINVENTI_VOP_DIRECTORY=true.
Schedule::command('sepa:finventi-vop-directory')
    ->everyFifteenMinutes()
    ->description('Send our SEPA IBANs and holder names to the Finventi payee check list')
    ->withoutOverlapping()
    ->onOneServer();

// SEPA operator queue: payments stuck after their debit, refunds that were
// never booked (booked here) and instant payments unknown for too long.
Schedule::command('sepa:scan-exceptions')
    ->everyFiveMinutes()
    ->description('Scan SEPA payments for the operator exception queue')
    ->withoutOverlapping();

// Nightly backup (spatie/laravel-backup): the database dump (the event store
// is the ledger) plus the stored files listed in config/backup.php
// (regulatory and reconciliation reports, contracts, public uploads), in one
// archive encrypted with BACKUP_ARCHIVE_PASSWORD. Destination disk is
// BACKUP_DISK (default `local`; production must point it at an off-server
// disk — see docs/10-OPERATIONS/PRODUCTION_READINESS_CHECKLIST.md). Production-only:
// dev/demo boxes don't need nightly dumps and lack the bucket credentials.
// Failures hit Log::critical, which reaches Slack via the LOG stack when
// LOG_SLACK_WEBHOOK_URL is set (PR #1133).
Schedule::command('backup:run')
    ->dailyAt('01:30')
    ->timezone('UTC')
    ->environments(['production'])
    ->description('Nightly database and stored-files backup to the BACKUP_DISK destination (spatie/laravel-backup)')
    ->appendOutputTo(storage_path('logs/backup-run.log'))
    ->withoutOverlapping()
    ->onSuccess(fn () => app(OperationsMarks::class)->success('backup'))
    ->onFailure(function () {
        Log::critical('backup:run failed — nightly database and files backup did not complete. The stated RPO is unbacked until this is fixed.');
        app(OperationsMarks::class)->failure('backup', 'The nightly backup did not complete.');
    });

// Prune old backups per the retention strategy in config/backup.php
// (7 days everything, then daily/weekly/monthly thinning). Offset from
// backup:run so cleanup never races a dump in progress.
Schedule::command('backup:clean')
    ->dailyAt('02:30')
    ->timezone('UTC')
    ->environments(['production'])
    ->description('Prune old backups per the config/backup.php retention strategy')
    ->appendOutputTo(storage_path('logs/backup-clean.log'))
    ->withoutOverlapping()
    ->onFailure(function () {
        Log::critical('backup:clean failed — old backups are not being pruned; the backup disk will eventually fill.');
    });

// Every five minutes: record that the scheduler runs, for the operations
// checks, and ping the scheduler heartbeat (OPS_HEARTBEAT_SCHEDULER_URL) so
// the external monitor alerts when scheduled jobs stop.
Schedule::call(fn () => app(OperationsMarks::class)->success('scheduler'))
    ->everyFiveMinutes()
    ->name('operations:scheduler-heartbeat')
    ->description('Operations scheduler heartbeat');
