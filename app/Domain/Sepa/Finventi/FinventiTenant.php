<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

/**
 * Names the Finventi tenant this installation talks to: the environment
 * (sandbox or production) and the tenant id. Finventi ids are unique only
 * within one tenant, so every row we keep about a Finventi transaction,
 * cancellation or account carries this key, and a sandbox and a production
 * tenant can share one database without mixing their records.
 */
final class FinventiTenant
{
    public static function key(): string
    {
        $environment = strtolower(trim((string) config('sepa.finventi.environment', 'sandbox')));
        $tenant = trim((string) config('sepa.finventi.tenant_id', ''));

        return mb_substr(($environment === '' ? 'sandbox' : $environment) . ':' . $tenant, 0, 100);
    }
}
