<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

/**
 * @return array{name: string, category: string, result: string, detail: string}
 */
function sepaOpsCheck(): array
{
    Artisan::call('ops:verify-env', ['--json' => true]);

    /** @var array{checks: list<array{name: string, category: string, result: string, detail: string}>} $decoded */
    $decoded = json_decode(Artisan::output(), true);

    return collect($decoded['checks'])->keyBy('name')->get('sepa.transport') ?? ['name' => 'sepa.transport', 'category' => '', 'result' => 'MISSING', 'detail' => ''];
}

it('is off by default', function (): void {
    expect(config('sepa.enabled'))->toBeFalse()
        ->and(config('sepa.transport'))->toBe('simulator');
});

it('skips the transport check while SEPA is off', function (): void {
    config(['sepa.enabled' => false]);

    expect(sepaOpsCheck()['result'])->toBe('SKIP');
});

it('fails the production gate with the simulator', function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->app['env'] = 'production';

    try {
        expect(sepaOpsCheck()['result'])->toBe('FAIL');
    } finally {
        $this->app['env'] = 'testing';
    }
});

it('fails while on without a BIC or bank code', function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'centrolink', 'sepa.participant_bic' => '', 'sepa.bank_code' => '']);

    expect(sepaOpsCheck()['result'])->toBe('FAIL');
});

it('passes while on with the CENTROlink transport and its codes', function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'centrolink', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);

    expect(sepaOpsCheck()['result'])->toBe('PASS');
});
