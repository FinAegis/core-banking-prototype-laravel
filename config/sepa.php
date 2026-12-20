<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| SEPA credit transfers through CENTROlink
|--------------------------------------------------------------------------
|
| Off by default. The demo runs it against the built-in CENTROlink simulator
| (SEPA_TRANSPORT=simulator). A licensed participant that has its own
| CENTROlink connection sets SEPA_TRANSPORT=centrolink and fills in the
| transport class. A participant that reaches the payment system through
| the Inventi Payment Platform (Finventi) sets SEPA_TRANSPORT=finventi and
| fills in the finventi section below. ops:verify-env fails the simulator in
| production.
|
*/

return [
    'enabled' => (bool) env('SEPA_ENABLED', false),

    // SEPA only for customers with a completed identity check (legal review
    // of 2026-12-18). The demo is exempt. Keep it on in production; the test
    // suite turns it off (tests/TestCase.php) and tests both sides.
    'identity_check_required' => (bool) env('SEPA_REQUIRE_IDENTITY_CHECK', true),

    // Releasing frozen money, sending a held payment and clearing a customer
    // hit take effect only after a second administrator with the compliance
    // officer role approves them in the admin panel (legal review of
    // 2026-12-18, point M8). Keep it on in production; the test suite turns
    // it off (tests/TestCase.php) and SepaFourEyesTest tests both sides.
    'four_eyes_required' => (bool) env('SEPA_FOUR_EYES_REQUIRED', true),

    // The identity check providers whose results SEPA trusts: their names
    // and birth dates come from a checked document. Comma separated.
    'identity_providers' => array_values(array_filter(array_map('trim', explode(',', (string) env('SEPA_IDENTITY_PROVIDERS', 'ondato'))))),

    // simulator | centrolink | finventi
    'transport' => (string) env('SEPA_TRANSPORT', 'simulator'),

    // The participant's BIC and its five-digit bank code in Lithuanian IBANs.
    'participant_bic' => (string) env('SEPA_PARTICIPANT_BIC', ''),
    'bank_code'       => (string) env('SEPA_BANK_CODE', ''),

    // SEPA Instant: the scheme answers within 10 seconds. A payment without a
    // final status after the limit plus the grace time becomes "unknown" and
    // a status inquiry (pacs.028) is sent. The scheme has no maximum amount
    // since the 2025 rulebook; max_amount is an optional cap of our own.
    'instant' => [
        'max_amount'      => (string) env('SEPA_INSTANT_MAX_AMOUNT', ''),
        'timeout_seconds' => 10,
        'grace_seconds'   => 5,
    ],

    // Operator exception queue (sepa:scan-exceptions every five minutes): a
    // payment still pending this many minutes after its debit, and an
    // instant payment unknown for this many hours, each open a case.
    'exceptions' => [
        'stuck_pending_minutes' => 15,
        'unknown_hours'         => 1,
        // Rejected and returned payments changed in this many days are
        // checked for a missing refund. Older ones were checked already.
        'refund_scan_days' => 7,
        // A payment held or frozen for a check is escalated after this many
        // working days, and the customer is told after the second limit
        // (legal review of 2026-12-18, point S2).
        'check_escalate_working_days' => (int) env('SEPA_CHECK_ESCALATE_WORKING_DAYS', 1),
        'check_alert_working_days'    => (int) env('SEPA_CHECK_ALERT_WORKING_DAYS', 3),
    ],

    // Report tasks for sanctions holds (legal review of 2026-12-18, point
    // M4). A task is due at the end of this many Lithuanian working days
    // after the day the hold started; money for a customer already confirmed
    // as listed gets the second number. A task closes by itself when the
    // check found no match and the money was released, unless
    // close_when_cleared is false (then every hold needs a decision).
    'reports' => [
        'due_working_days'        => (int) env('SEPA_REPORT_DUE_WORKING_DAYS', 2),
        'credit_due_working_days' => (int) env('SEPA_REPORT_CREDIT_DUE_WORKING_DAYS', 1),
        'close_when_cleared'      => (bool) env('SEPA_REPORT_CLOSE_WHEN_CLEARED', true),
    ],

    // The on-call person (legal review point S7): a new customer hit, money
    // for a frozen customer and a report deadline page this address, which
    // the institution's paging tool turns into an alert. The critical log
    // gets the same line.
    'on_call' => [
        'email' => (string) env('SEPA_ON_CALL_EMAIL', ''),
    ],

    // Verification of Payee: the payee's name is checked against the IBAN
    // before a payment is sent. A result other than a match needs the
    // customer's confirmation (payee_check_accepted). simulated = the demo
    // check (ops:verify-env fails it in production). finventi = Finventi's
    // separate payee check service, with the tenant of the finventi section
    // below and its own API client (finventi.vop). It works whatever
    // transport moves the money.
    'vop' => [
        'provider' => (string) env('SEPA_VOP_PROVIDER', 'simulated'),
        // On the demo a check of our own IBAN shows a name only for the
        // person asking or for a seeded demo persona with an email here.
        'demo_persona_domains' => ['gcu.global'],
    ],

    // Sanctions and anti-money-laundering screening of the other party, on
    // both paths. simulated = a made-up list for the demo (ops:verify-env
    // fails it in production). An error, or an answer slower than budget_ms,
    // refuses an outgoing payment and rejects an incoming one.
    'screening' => [
        'provider'        => (string) env('SEPA_SCREENING_PROVIDER', 'simulated'),
        'budget_ms'       => 2000,
        'simulated_names' => ['SANCTIONED PERSON', 'BLOCKED COMPANY LTD'],

        // A clearance is reviewed at least this often, and a case opens this
        // many days before it is due (legal review of 2026-12-18, point M7).
        'clearance_review_months'      => (int) env('SEPA_CLEARANCE_REVIEW_MONTHS', 12),
        'clearance_review_notice_days' => (int) env('SEPA_CLEARANCE_REVIEW_NOTICE_DAYS', 30),

        // An instant payment is not screened one by one only when the other
        // bank is in the European Union (Regulation (EU) No 260/2012, Article
        // 5d(2); legal review of 2026-12-18, point M3). Every country we can
        // read for that bank counts: the IBAN's and the BIC's (and, incoming,
        // the BIC of the bank that sent it). Norway, Iceland and
        // Liechtenstein are screened until the institution's lawyer decides.
        'instant_ban_countries' => [
            'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU',
            'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
        ],

        // Countries under a country measure: a payment with a bank there is
        // held (ordinary), refused (instant, outgoing) or frozen (incoming)
        // for an operator, whatever the names, on every rail (SEPA, SWIFT,
        // T2, direct debits; ScreeningGate). Comma separated, empty by
        // default.
        'blocked_countries' => array_values(array_filter(array_map(
            static fn (string $code): string => strtoupper(trim($code)),
            explode(',', (string) env('SEPA_SCREENING_BLOCKED_COUNTRIES', '')),
        ))),

        // provider "eu": the EU consolidated sanctions list (Financial
        // Sanctions Files, published by the European Commission), imported by
        // sepa:sanctions-import every hour. The token in the default address
        // is a public one, not a secret. A list not checked for
        // max_age_hours makes screening answer "unavailable": 25 hours is one
        // calendar day plus one import window (legal review of 2026-12-18,
        // point M6). The first failed import pages the person on call. A file with
        // fewer than min_entities subjects never replaces the active list.
        // Our own customers (CustomerScreening): a stored result older than
        // this is checked again before the customer's next payment.
        'customers' => [
            'max_age_hours' => 24,
        ],

        'eu' => [
            // Empty = EuSanctionsListImporter::DEFAULT_URL, the public link.
            'url'             => (string) env('SEPA_EU_SANCTIONS_URL', ''),
            'max_age_hours'   => 25,
            'min_entities'    => 1000,
            'max_bytes'       => 209715200,
            'timeout_seconds' => 120,
        ],

        // The imported lists provider "eu" screens against (legal review of
        // 2026-12-18, point M5): "eu" the European Union list, "un" the
        // United Nations Security Council list, "lt" the list of companies
        // that sanctioned persons own or control, published by the
        // Lithuanian Financial Crime Investigation Service. Each one fails
        // closed on its own, with the same max_age_hours rule as the EU list.
        // ops:verify-env fails in production when one of them is left out.
        'lists' => array_values(array_filter(array_map(
            static fn (string $name): string => strtolower(trim($name)),
            explode(',', (string) env('SEPA_SANCTIONS_LISTS', 'eu,un,lt')),
        ))),

        'un' => [
            // Empty = UnSanctionsListImporter::DEFAULT_URL, the public link.
            'url'             => (string) env('SEPA_UN_SANCTIONS_URL', ''),
            'max_age_hours'   => 25,
            'min_entities'    => 500,
            'max_bytes'       => 52428800,
            'timeout_seconds' => 120,
        ],

        'lt' => [
            // The file's address changes with every upload, so it is read
            // from the service's list page unless url is set.
            'url'             => (string) env('SEPA_LT_SANCTIONS_URL', ''),
            'page_url'        => (string) env('SEPA_LT_SANCTIONS_PAGE_URL', ''),
            'max_age_hours'   => 25,
            'min_entities'    => 1,
            'max_bytes'       => 10485760,
            'timeout_seconds' => 60,
        ],

        // OpenSanctions data, list "os" (sanctions step 5f, off by default;
        // spec docs/superpowers/specs/2026-12-20-sepa-opensanctions-design.md):
        // the entries OpenSanctions shows on these datasets, and the
        // companies they own or control. The data is licensed: the import
        // reads the index of the data delivery service with the token (a
        // secret), which goes to that host only. Add "os" to
        // SEPA_SANCTIONS_LISTS after the first import by hand
        // (sepa:sanctions-import --list=os).
        'os' => [
            // Empty = OpenSanctionsImporter::DEFAULT_URL, the index of the
            // sanctions collection on the data delivery service.
            'url'      => (string) env('SEPA_OPENSANCTIONS_URL', ''),
            'token'    => (string) env('SEPA_OPENSANCTIONS_TOKEN', ''),
            'datasets' => array_values(array_filter(array_map(
                static fn (string $name): string => strtolower(trim($name)),
                explode(',', (string) env('SEPA_OPENSANCTIONS_DATASETS', 'eu_fsf,eu_journal_sanctions,un_sc_sanctions,lt_fiu_freezes')),
            ))),
            'max_age_hours'   => 25,
            'min_entities'    => 2000,
            'max_bytes'       => 1073741824,
            'timeout_seconds' => 600,
        ],

        // Lists that exist only as a table on a web page. Their people are
        // entered by hand; sepa:sanctions-watch reads the table every hour
        // and opens a task when it changes.
        'watched_pages' => [
            'fntt_terrorism' => [
                'url'   => (string) env('SEPA_FNTT_TERRORISM_PAGE_URL', 'https://fntt.lrv.lt/lt/tarptautines-finansines-sankcijos/JT-STR-1373-sarasas/'),
                'title' => 'terrorism list of the Financial Crime Investigation Service',
            ],
        ],
    ],

    'simulator' => [
        // The BIC of the simulated other bank that pays FinAegis customers.
        'counterparty_bic' => (string) env('SEPA_SIMULATOR_COUNTERPARTY_BIC', 'SIMULTXXXXX'),
        // The account of the simulated other bank that pays demo visitors
        // (the wallet's "other bank" page), and its largest payment.
        'counterparty_iban' => (string) env('SEPA_SIMULATOR_COUNTERPARTY_IBAN', 'DE89370400440532013000'),
        'pay_in_max_amount' => (string) env('SEPA_SIMULATOR_PAY_IN_MAX_AMOUNT', '1000.00'),
    ],

    // The Inventi Payment Platform (Finventi), used when SEPA_TRANSPORT is
    // finventi. It sends our credit transfers through its JSON API, reports
    // their status by signed webhook, and lets us answer and return payments
    // we receive. The defaults point at the sandbox. Production uses
    // https://auth.finventi.com and https://api.pgw.finventi.com, with
    // SEPA_FINVENTI_ENVIRONMENT=production so that webhooks are checked with
    // the production key. An empty value means the sandbox default. The
    // tenant id and the client secret come from Inventi during onboarding.
    'finventi' => [
        // sandbox | production: picks the published webhook signing key.
        'environment'   => (string) (env('SEPA_FINVENTI_ENVIRONMENT') ?: 'sandbox'),
        'auth_url'      => (string) (env('SEPA_FINVENTI_AUTH_URL') ?: 'https://auth.sandbox.finventi.com'),
        'api_url'       => (string) (env('SEPA_FINVENTI_API_URL') ?: 'https://api.pgw-sandbox.finventi.com'),
        'tenant_id'     => (string) env('SEPA_FINVENTI_TENANT_ID', ''),
        'client_id'     => (string) (env('SEPA_FINVENTI_CLIENT_ID') ?: 'api-sepa-gateway-client'),
        'client_secret' => (string) env('SEPA_FINVENTI_CLIENT_SECRET', ''),

        // A second API client that signs payments Finventi holds for a
        // signature (status TO_SIGN) when the tenant has signing switched
        // on. Finventi requires it to be a different client from the one
        // that created the payment. An admin approves each payment in our
        // admin or with sepa:finventi-sign. Finventi signs a payment made
        // through its API only through its API, so when this is empty a held
        // payment can only be cancelled (and the customer refunded).
        'signing_client_id'     => (string) env('SEPA_FINVENTI_SIGNING_CLIENT_ID', ''),
        'signing_client_secret' => (string) env('SEPA_FINVENTI_SIGNING_CLIENT_SECRET', ''),

        // Empty means the key Inventi publishes for the environment above.
        // Set it (PEM, line breaks may be written as \n) when Inventi
        // rotates its key, together with the new signature header version.
        'webhook_public_key'        => (string) env('SEPA_FINVENTI_WEBHOOK_PUBLIC_KEY', ''),
        'webhook_signature_version' => (int) (env('SEPA_FINVENTI_WEBHOOK_SIGNATURE_VERSION') ?: 1),
        // A webhook signed longer ago than this is refused. Inventi signs
        // every retry again, so retries are not refused by this check.
        'webhook_max_age_seconds' => 300,

        'timeout_seconds'         => 20,
        'connect_timeout_seconds' => 5,
        // An answer to an incoming instant payment must reach Inventi within
        // five seconds, so that call waits less.
        'instant_answer_timeout_seconds' => 3,

        // sepa:finventi-sync looks at an outgoing payment without a final
        // status once it is this old, and again after the same time. An
        // ordinary transfer that Inventi does not know is sent again with
        // the same idempotency key, which never creates a second payment,
        // but only within retry_hours of its submission.
        'sync_after_seconds' => 120,
        'retry_hours'        => 24,
        // One run checks at most this many outgoing payments. Those never
        // checked come first, so a long queue is worked through in turn.
        'sync_batch_size' => 200,
        // Each run also reads the payments we received, starting from where
        // the last run stopped less the overlap, so that one created just
        // before the last run is still seen. When nothing is stored yet, or
        // the stored point is older, the list starts this many hours back.
        'incoming_overlap_minutes' => 30,
        'incoming_lookback_hours'  => 24,
        // An incoming instant payment that waits for our answer must be
        // answered within instant_limit_seconds of the webhook. Reading the
        // payment, the decision and the answer share instant_budget_seconds,
        // which leaves a margin, and a later answer is logged as an error.
        'instant_budget_seconds' => 4.0,
        'instant_limit_seconds'  => 5,
        // We credit a received instant payment when Finventi reports it
        // completed, not when we accept it. One accepted but not completed
        // after this many minutes goes to the operator.
        'instant_settle_minutes' => 30,

        // Finventi processes payments only for accounts registered in its
        // platform (the Accounts API, a paid add-on with three free
        // accounts). When this is on, sepa:finventi-sync registers each SEPA
        // IBAN allocated in the last register_new_hours; older ones are
        // registered with sepa:finventi-register-accounts --apply.
        'register_accounts' => (bool) env('SEPA_FINVENTI_REGISTER_ACCOUNTS', false),

        // The tenant (environment:tenant id) that Finventi rows from before
        // the tenant scoping belong to. Needed only when such rows exist: the
        // migration refuses to guess, and their old message ids are read only
        // for this tenant.
        'existing_rows_tenant_key' => (string) env('SEPA_FINVENTI_EXISTING_ROWS_TENANT_KEY', ''),
        'register_new_hours'       => 24,

        // Finventi's separate Verification of Payee service. It has its own
        // host and its own API client of our tenant (api-vop-client, its
        // secret in the Finventi dashboard), and signs in at the same auth
        // server. Production uses https://api.vop.finventi.com. Real checks
        // of other banks' customers need our own qualified website
        // certificate (QWAC) enabled at Finventi; before that its sandbox
        // answers from fixed test accounts.
        'vop' => [
            'api_url'         => (string) (env('SEPA_FINVENTI_VOP_API_URL') ?: 'https://api.vop-sandbox.finventi.com'),
            'client_id'       => (string) (env('SEPA_FINVENTI_VOP_CLIENT_ID') ?: 'api-vop-client'),
            'client_secret'   => (string) env('SEPA_FINVENTI_VOP_CLIENT_SECRET', ''),
            'timeout_seconds' => 5,

            // Our side of the check: when another bank asks whether a name
            // belongs to one of our IBANs, Finventi answers from the list we
            // give it. With this on, sepa:finventi-vop-directory (every
            // fifteen minutes) adds each SEPA IBAN with its holder's name,
            // sends a changed name, and takes an IBAN off once its holder is
            // gone. Names and IBANs go to Finventi, so the privacy notice
            // must name Finventi before this is switched on. Not needed when
            // the Finventi Accounts API add-on keeps that list instead.
            'directory'             => (bool) env('SEPA_FINVENTI_VOP_DIRECTORY', false),
            'directory_batch_size'  => 100,
            'directory_max_per_run' => 2000,
        ],

        // The other payment rails Finventi offers next to SEPA credit
        // transfers. Each one has its own switch, and every switch is off
        // by default. A rail works only while SEPA runs on the Finventi
        // transport. ops:verify-env checks the settings of a rail that is on.
        //
        // SEPA Direct Debit, Core scheme. With collections on, our customers
        // collect money from other banks' accounts under a mandate they hold.
        // With debits on, collections that other banks send against our
        // customers' accounts are booked, refused or sent back here. A
        // collection settles on a TARGET business day: at least the next
        // one when it is created before the cut-off (Vilnius time), and at
        // most max_days_ahead calendar days ahead.
        'sdd' => [
            'collections_enabled' => (bool) env('SEPA_FINVENTI_SDD_COLLECTIONS_ENABLED', false),
            'debits_enabled'      => (bool) env('SEPA_FINVENTI_SDD_DEBITS_ENABLED', false),
            'cutoff'              => '11:15',
            'cutoff_timezone'     => 'Europe/Vilnius',
            'max_days_ahead'      => 14,
        ],

        // SWIFT transfers abroad and in other currencies, sent and received.
        // currencies lists the currencies a customer may send; each one must
        // also be an asset of our ledger. The settlement account is the
        // account at the correspondent bank that pays our SWIFT transfers;
        // Inventi names it during onboarding. charge_bearer is SHAR (each side
        // pays its own bank), DEBT (we pay all charges) or CRED (the payee
        // pays).
        'swift' => [
            'enabled'           => (bool) env('SEPA_FINVENTI_SWIFT_ENABLED', false),
            'currencies'        => (string) (env('SEPA_FINVENTI_SWIFT_CURRENCIES') ?: 'EUR'),
            'settlement_iban'   => (string) env('SEPA_FINVENTI_SWIFT_SETTLEMENT_IBAN', ''),
            'settlement_bic'    => (string) env('SEPA_FINVENTI_SWIFT_SETTLEMENT_BIC', ''),
            'settlement_method' => (string) (env('SEPA_FINVENTI_SWIFT_SETTLEMENT_METHOD') ?: 'INDA'),
            'charge_bearer'     => (string) (env('SEPA_FINVENTI_SWIFT_CHARGE_BEARER') ?: 'SHAR'),
        ],

        // TARGET2 (T2 RTGS): large euro payments settled in central bank
        // money. Finventi's API takes T2 payments we receive and their
        // returns. It offers no API call to create a T2 payment; those are
        // made in the Finventi dashboard.
        't2' => [
            'enabled' => (bool) env('SEPA_FINVENTI_T2_ENABLED', false),
        ],
    ],
];
