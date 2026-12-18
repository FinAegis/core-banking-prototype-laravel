<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Operations checks and the external monitor
|--------------------------------------------------------------------------
|
| GET /api/v1/ops/health answers only with OPS_HEALTH_TOKEN in the
| X-Ops-Token header; while the token is empty the endpoint does not exist.
| Each heartbeat URL is pinged after its job succeeds (BetterStack alerts
| when a ping does not arrive in time). Leave a URL empty to skip its ping.
|
*/

return [
    'health_token' => (string) env('OPS_HEALTH_TOKEN', ''),

    'heartbeats' => [
        'scheduler' => (string) env('OPS_HEARTBEAT_SCHEDULER_URL', ''),
        'backup'    => (string) env('OPS_HEARTBEAT_BACKUP_URL', ''),
        'ledger'    => (string) env('OPS_HEARTBEAT_LEDGER_URL', ''),
    ],

    // Queues whose waiting jobs are counted. Horizon on zelta.app works these.
    'queues' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('OPS_QUEUES', 'default,webhooks,events,ledger,transactions,transfers,broadcasts,mobile')),
    ))),

    // Waiting jobs on one queue: a warning from queue_warn, a failure from queue_fail.
    'queue_warn' => (int) env('OPS_QUEUE_WARN', 200),
    'queue_fail' => (int) env('OPS_QUEUE_FAIL', 2000),
];
