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
| transport class; ops:verify-env fails the simulator in production.
|
*/

return [
    'enabled' => (bool) env('SEPA_ENABLED', false),

    // simulator | centrolink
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
    ],

    // Verification of Payee: the payee's name is checked against the IBAN
    // before a payment is sent. A result other than a match needs the
    // customer's confirmation (payee_check_accepted). simulated = the demo
    // check (ops:verify-env fails it in production).
    'vop' => [
        'provider' => (string) env('SEPA_VOP_PROVIDER', 'simulated'),
    ],

    // Sanctions and anti-money-laundering screening of the other party, on
    // both paths. simulated = a made-up list for the demo (ops:verify-env
    // fails it in production). An error, or an answer slower than budget_ms,
    // refuses an outgoing payment and rejects an incoming one.
    'screening' => [
        'provider'        => (string) env('SEPA_SCREENING_PROVIDER', 'simulated'),
        'budget_ms'       => 2000,
        'simulated_names' => ['SANCTIONED PERSON', 'BLOCKED COMPANY LTD'],

        // provider "eu": the EU consolidated sanctions list (Financial
        // Sanctions Files, published by the European Commission), imported by
        // sepa:sanctions-import every three hours. The token in the default
        // address is a public one, not a secret. A list not checked for
        // max_age_hours makes screening answer "unavailable". A file with
        // fewer than min_entities subjects never replaces the active list.
        // Our own customers (CustomerScreening): a stored result older than
        // this is checked again before the customer's next payment.
        'customers' => [
            'max_age_hours' => 24,
        ],

        'eu' => [
            // Empty = EuSanctionsListImporter::DEFAULT_URL, the public link.
            'url'             => (string) env('SEPA_EU_SANCTIONS_URL', ''),
            'max_age_hours'   => 48,
            'min_entities'    => 1000,
            'max_bytes'       => 209715200,
            'timeout_seconds' => 120,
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
];
