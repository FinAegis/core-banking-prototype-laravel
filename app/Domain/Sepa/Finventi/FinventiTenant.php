<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use RuntimeException;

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

    /**
     * The tenant that Finventi rows from before the tenant scoping belong to.
     * Those rows carry no tenant, and the tenant configured when the
     * migration runs may already be another one (for example production
     * after the sandbox), so it is never guessed: an operator names it in
     * SEPA_FINVENTI_EXISTING_ROWS_TENANT_KEY, as environment:tenant id.
     *
     * @throws RuntimeException when it is not named
     */
    public static function keyForExistingRows(): string
    {
        $key = trim((string) config('sepa.finventi.existing_rows_tenant_key', ''));
        if ($key === '' || ! str_contains($key, ':')) {
            throw new RuntimeException('Finventi rows from before the tenant scoping exist, and it is not known which Finventi tenant they belong to. Set SEPA_FINVENTI_EXISTING_ROWS_TENANT_KEY to that tenant as environment:tenant id (for example sandbox:tenant1) and run the migration again.');
        }

        return mb_substr($key, 0, 100);
    }

    /**
     * True when the rows from before the tenant scoping belong to the
     * tenant configured now. Only then are their untagged message ids read.
     */
    public static function ownsExistingRows(): bool
    {
        $key = trim((string) config('sepa.finventi.existing_rows_tenant_key', ''));

        return $key !== '' && $key === self::key();
    }
}
