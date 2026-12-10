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

    'simulator' => [
        // The BIC of the simulated other bank that pays FinAegis customers.
        'counterparty_bic' => (string) env('SEPA_SIMULATOR_COUNTERPARTY_BIC', 'SIMULTXXXXX'),
    ],
];
