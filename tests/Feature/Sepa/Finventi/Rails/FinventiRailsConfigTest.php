<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Tests\Support\RefusalCode;

/**
 * @return array{name: string, category: string, result: string, detail: string}
 */
function finventiRailsCheck(): array
{
    Artisan::call('ops:verify-env', ['--json' => true]);

    /** @var array{checks: list<array{name: string, category: string, result: string, detail: string}>} $decoded */
    $decoded = json_decode(Artisan::output(), true);

    return collect($decoded['checks'])->keyBy('name')->get('sepa.finventi_rails') ?? ['name' => 'sepa.finventi_rails', 'category' => '', 'result' => 'MISSING', 'detail' => ''];
}

function finventiRailsBase(): void
{
    config([
        'sepa.enabled'                => true,
        'sepa.transport'              => 'finventi',
        'sepa.participant_bic'        => 'FINALT21XXX',
        'sepa.bank_code'              => '12345',
        'sepa.finventi.tenant_id'     => 'tenant1',
        'sepa.finventi.client_secret' => 'secret-1',
    ]);
}

it('keeps every rail off by default', function (): void {
    expect(config('sepa.finventi.sdd.collections_enabled'))->toBeFalse()
        ->and(config('sepa.finventi.sdd.debits_enabled'))->toBeFalse()
        ->and(config('sepa.finventi.swift.enabled'))->toBeFalse()
        ->and(config('sepa.finventi.t2.enabled'))->toBeFalse();
});

it('skips the rails check while every rail is off', function (): void {
    finventiRailsBase();

    expect(finventiRailsCheck()['result'])->toBe('SKIP');
});

it('fails a rail that is on while SEPA does not run on the Finventi transport', function (): void {
    finventiRailsBase();
    config(['sepa.transport' => 'centrolink', 'sepa.finventi.t2.enabled' => true]);

    $check = finventiRailsCheck();
    expect($check['result'])->toBe('FAIL')
        ->and($check['detail'])->toContain('SEPA_TRANSPORT=finventi');
});

it('fails SWIFT without its settlement account and with a currency the ledger does not know', function (): void {
    finventiRailsBase();
    config([
        'sepa.finventi.swift.enabled'         => true,
        'sepa.finventi.swift.settlement_iban' => '',
        'sepa.finventi.swift.currencies'      => 'EUR,ZZZ',
    ]);

    $check = finventiRailsCheck();
    expect($check['result'])->toBe('FAIL')
        ->and($check['detail'])->toContain('SEPA_FINVENTI_SWIFT_SETTLEMENT_IBAN')
        ->and($check['detail'])->toContain('ZZZ');
});

it('fails a SWIFT charge bearer or settlement method that Finventi does not take', function (): void {
    finventiRailsBase();
    config([
        'sepa.finventi.swift.enabled'           => true,
        'sepa.finventi.swift.settlement_iban'   => 'GB29NWBK60161331926819',
        'sepa.finventi.swift.charge_bearer'     => 'SLEV',
        'sepa.finventi.swift.settlement_method' => 'COVE',
    ]);

    $check = finventiRailsCheck();
    expect($check['result'])->toBe('FAIL')
        ->and($check['detail'])->toContain('SEPA_FINVENTI_SWIFT_CHARGE_BEARER')
        ->and($check['detail'])->toContain('SEPA_FINVENTI_SWIFT_SETTLEMENT_METHOD');
});

it('passes the rails that are on with their settings and names them', function (): void {
    finventiRailsBase();
    config([
        'sepa.finventi.sdd.collections_enabled' => true,
        'sepa.finventi.sdd.debits_enabled'      => true,
        'sepa.finventi.swift.enabled'           => true,
        'sepa.finventi.swift.settlement_iban'   => 'GB29NWBK60161331926819',
        'sepa.finventi.swift.currencies'        => 'EUR',
        'sepa.finventi.t2.enabled'              => true,
    ]);

    $check = finventiRailsCheck();
    expect($check['result'])->toBe('PASS')
        ->and($check['detail'])->toContain('direct debit collections')
        ->and($check['detail'])->toContain('SWIFT')
        ->and($check['detail'])->toContain('T2');
});

it('never sends a rail scheme through the SEPA credit transfer service', function (App\Domain\Sepa\Enums\SepaScheme $scheme): void {
    $user = App\Models\User::factory()->create();
    $account = App\Domain\Account\Models\Account::factory()->create(['user_uuid' => $user->uuid]);

    expect(RefusalCode::of(fn () => app(App\Domain\Sepa\Services\SepaPaymentService::class)->send($user, new App\Domain\Sepa\DataObjects\OutgoingPayment(
        $account->uuid,
        'Payee',
        'DE89370400440532013000',
        null,
        '1.00',
        null,
        'k-' . $scheme->value,
        $scheme,
    ))))->toBe('ERR_FINVENTI_001');
})->with([
    'direct debit' => [App\Domain\Sepa\Enums\SepaScheme::SddCore],
    'SWIFT'        => [App\Domain\Sepa\Enums\SepaScheme::Swift],
    'T2'           => [App\Domain\Sepa\Enums\SepaScheme::T2],
]);
