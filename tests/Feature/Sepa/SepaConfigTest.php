<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

/**
 * @return array{name: string, category: string, result: string, detail: string}
 */
function sepaOpsCheck(string $name = 'sepa.transport'): array
{
    Artisan::call('ops:verify-env', ['--json' => true]);

    /** @var array{checks: list<array{name: string, category: string, result: string, detail: string}>} $decoded */
    $decoded = json_decode(Artisan::output(), true);

    return collect($decoded['checks'])->keyBy('name')->get($name) ?? ['name' => $name, 'category' => '', 'result' => 'MISSING', 'detail' => ''];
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

it('fails the simulated name check and screening in production', function (): void {
    config([
        'sepa.enabled'            => true,
        'sepa.transport'          => 'centrolink',
        'sepa.participant_bic'    => 'FINALT21XXX',
        'sepa.bank_code'          => '12345',
        'sepa.vop.provider'       => 'simulated',
        'sepa.screening.provider' => 'simulated',
    ]);
    $this->app['env'] = 'production';

    try {
        $vop = sepaOpsCheck('sepa.vop');
        $screening = sepaOpsCheck('sepa.screening');
    } finally {
        $this->app['env'] = 'testing';
    }

    expect($vop['result'])->toBe('FAIL')
        ->and($vop['detail'])->toContain('SEPA_VOP_PROVIDER')
        ->and($screening['result'])->toBe('FAIL')
        ->and($screening['detail'])->toContain('SEPA_SCREENING_PROVIDER');
});

it('passes the simulated name check and screening outside production with a note', function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);

    expect(sepaOpsCheck('sepa.vop')['result'])->toBe('PASS')
        ->and(sepaOpsCheck('sepa.vop')['detail'])->toContain('simulated')
        ->and(sepaOpsCheck('sepa.screening')['result'])->toBe('PASS')
        ->and(sepaOpsCheck('sepa.screening')['detail'])->toContain('simulated');
});

it('fails a screening provider that is not installed', function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345', 'sepa.screening.provider' => 'nosuchlist']);

    expect(sepaOpsCheck('sepa.screening')['result'])->toBe('FAIL');
});

it('skips the name check and screening while SEPA is off', function (): void {
    config(['sepa.enabled' => false]);

    expect(sepaOpsCheck('sepa.vop')['result'])->toBe('SKIP')
        ->and(sepaOpsCheck('sepa.screening')['result'])->toBe('SKIP');
});

it('fails the EU list screening before the first import', function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345', 'sepa.screening.provider' => 'eu']);

    $check = sepaOpsCheck('sepa.screening');
    expect($check['result'])->toBe('FAIL')
        ->and($check['detail'])->toContain('sepa:sanctions-import');
});

it('fails the EU list screening when the list is stale, and passes a fresh one', function (): void {
    config([
        'sepa.enabled'                   => true,
        'sepa.transport'                 => 'simulator',
        'sepa.participant_bic'           => 'FINALT21XXX',
        'sepa.bank_code'                 => '12345',
        'sepa.screening.provider'        => 'eu',
        'sepa.screening.eu.min_entities' => 1,
    ]);
    app(App\Domain\Sepa\Screening\EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));

    $fresh = sepaOpsCheck('sepa.screening');
    expect($fresh['result'])->toBe('PASS')
        ->and($fresh['detail'])->toContain('2026-12-10');

    $this->travel(49)->hours();

    $stale = sepaOpsCheck('sepa.screening');
    expect($stale['result'])->toBe('FAIL')
        ->and($stale['detail'])->toContain('48 hours');
});
