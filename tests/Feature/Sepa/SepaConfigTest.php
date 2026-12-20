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

it('fails the EU list screening when the list is stale, and accepts a fresh one', function (): void {
    config([
        'sepa.enabled'                   => true,
        'sepa.transport'                 => 'simulator',
        'sepa.participant_bic'           => 'FINALT21XXX',
        'sepa.bank_code'                 => '12345',
        'sepa.screening.provider'        => 'eu',
        'sepa.screening.eu.min_entities' => 1,
    ]);
    app(App\Domain\Sepa\Screening\EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));

    // Only the European Union list is configured here (TestCase), which is
    // a warning outside production.
    $fresh = sepaOpsCheck('sepa.screening');
    expect($fresh['result'])->toBe('WARN')
        ->and($fresh['detail'])->toContain('2026-12-10');

    $this->travel(26)->hours();

    $stale = sepaOpsCheck('sepa.screening');
    expect($stale['result'])->toBe('FAIL')
        ->and($stale['detail'])->toContain('25 hours');
});

it('fails the Finventi transport without its tenant and client secret', function (): void {
    config([
        'sepa.enabled'                => true,
        'sepa.transport'              => 'finventi',
        'sepa.participant_bic'        => 'FINALT21XXX',
        'sepa.bank_code'              => '12345',
        'sepa.finventi.tenant_id'     => '',
        'sepa.finventi.client_secret' => '',
    ]);

    $check = sepaOpsCheck();
    expect($check['result'])->toBe('FAIL')
        ->and($check['detail'])->toContain('SEPA_FINVENTI_TENANT_ID')
        ->and($check['detail'])->toContain('SEPA_FINVENTI_CLIENT_SECRET');
});

it('fails the Finventi sandbox in production', function (): void {
    config([
        'sepa.enabled'                => true,
        'sepa.transport'              => 'finventi',
        'sepa.participant_bic'        => 'FINALT21XXX',
        'sepa.bank_code'              => '12345',
        'sepa.finventi.tenant_id'     => 'tenant1',
        'sepa.finventi.client_secret' => 'secret-1',
        'sepa.finventi.environment'   => 'sandbox',
    ]);
    $this->app['env'] = 'production';

    try {
        $check = sepaOpsCheck();
    } finally {
        $this->app['env'] = 'testing';
    }

    expect($check['result'])->toBe('FAIL')
        ->and($check['detail'])->toContain('sandbox');
});

it('passes the Finventi transport with its credentials and the production addresses', function (): void {
    config([
        'sepa.enabled'                => true,
        'sepa.transport'              => 'finventi',
        'sepa.participant_bic'        => 'FINALT21XXX',
        'sepa.bank_code'              => '12345',
        'sepa.finventi.tenant_id'     => 'tenant1',
        'sepa.finventi.client_secret' => 'secret-1',
        'sepa.finventi.environment'   => 'production',
        'sepa.finventi.auth_url'      => 'https://auth.finventi.com',
        'sepa.finventi.api_url'       => 'https://api.pgw.finventi.com',
    ]);

    $check = sepaOpsCheck();
    expect($check['result'])->toBe('PASS')
        ->and($check['detail'])->toContain('finventi');
});

it('fails the Finventi name check without the Finventi credentials, whatever the transport', function (): void {
    config([
        'sepa.enabled'                    => true,
        'sepa.transport'                  => 'simulator',
        'sepa.participant_bic'            => 'FINALT21XXX',
        'sepa.bank_code'                  => '12345',
        'sepa.vop.provider'               => 'finventi',
        'sepa.finventi.tenant_id'         => '',
        'sepa.finventi.client_secret'     => 'secret-1',
        'sepa.finventi.vop.client_secret' => '',
    ]);

    $check = sepaOpsCheck('sepa.vop');
    expect($check['result'])->toBe('FAIL')
        ->and($check['detail'])->toContain('SEPA_FINVENTI_TENANT_ID')
        ->and($check['detail'])->toContain('SEPA_FINVENTI_VOP_CLIENT_SECRET')
        ->and($check['detail'])->not->toContain('SEPA_FINVENTI_CLIENT_SECRET');
});

it('fails the Finventi name check against the payee check sandbox in production', function (): void {
    config([
        'sepa.enabled'                    => true,
        'sepa.transport'                  => 'centrolink',
        'sepa.participant_bic'            => 'FINALT21XXX',
        'sepa.bank_code'                  => '12345',
        'sepa.vop.provider'               => 'finventi',
        'sepa.finventi.tenant_id'         => 'tenant1',
        'sepa.finventi.vop.client_secret' => 'vop-secret-1',
        'sepa.finventi.environment'       => 'production',
        'sepa.finventi.auth_url'          => 'https://auth.finventi.com',
        'sepa.finventi.api_url'           => 'https://api.pgw.finventi.com',
        'sepa.finventi.vop.api_url'       => 'https://api.vop-sandbox.finventi.com',
    ]);
    $this->app['env'] = 'production';

    try {
        $check = sepaOpsCheck('sepa.vop');
    } finally {
        $this->app['env'] = 'testing';
    }

    expect($check['result'])->toBe('FAIL')
        ->and($check['detail'])->toContain('SEPA_FINVENTI_VOP_API_URL');
});

it('fails the Finventi name check against the sandbox in production, whatever the transport', function (): void {
    config([
        'sepa.enabled'                    => true,
        'sepa.transport'                  => 'centrolink',
        'sepa.participant_bic'            => 'FINALT21XXX',
        'sepa.bank_code'                  => '12345',
        'sepa.vop.provider'               => 'finventi',
        'sepa.finventi.tenant_id'         => 'tenant1',
        'sepa.finventi.vop.client_secret' => 'vop-secret-1',
        'sepa.finventi.environment'       => 'sandbox',
    ]);
    $this->app['env'] = 'production';

    try {
        $check = sepaOpsCheck('sepa.vop');
    } finally {
        $this->app['env'] = 'testing';
    }

    expect($check['result'])->toBe('FAIL')
        ->and($check['detail'])->toContain('sandbox');
});

it('passes the Finventi name check with its credentials', function (): void {
    config([
        'sepa.enabled'                    => true,
        'sepa.transport'                  => 'simulator',
        'sepa.participant_bic'            => 'FINALT21XXX',
        'sepa.bank_code'                  => '12345',
        'sepa.vop.provider'               => 'finventi',
        'sepa.finventi.tenant_id'         => 'tenant1',
        'sepa.finventi.vop.client_secret' => 'vop-secret-1',
    ]);

    expect(sepaOpsCheck('sepa.vop')['result'])->toBe('PASS');
});

it('skips the Finventi name list while it is off', function (): void {
    expect(sepaOpsCheck('sepa.finventi.vop_directory')['result'])->toBe('SKIP');
});

it('fails the Finventi name list without SEPA or without its credentials', function (array $settings, string $expected): void {
    config(array_replace([
        'sepa.enabled'                    => true,
        'sepa.transport'                  => 'simulator',
        'sepa.participant_bic'            => 'FINALT21XXX',
        'sepa.bank_code'                  => '12345',
        'sepa.finventi.vop.directory'     => true,
        'sepa.finventi.tenant_id'         => 'tenant1',
        'sepa.finventi.vop.client_secret' => 'vop-secret-1',
    ], $settings));

    $check = sepaOpsCheck('sepa.finventi.vop_directory');
    expect($check['result'])->toBe('FAIL')
        ->and($check['detail'])->toContain($expected);
})->with([
    'SEPA off'  => [['sepa.enabled' => false], 'SEPA_ENABLED'],
    'no secret' => [['sepa.finventi.vop.client_secret' => ''], 'SEPA_FINVENTI_VOP_CLIENT_SECRET'],
    'no tenant' => [['sepa.finventi.tenant_id' => ''], 'SEPA_FINVENTI_TENANT_ID'],
]);

it('fails the Finventi name list against the sandbox in production', function (): void {
    config([
        'sepa.enabled'                    => true,
        'sepa.transport'                  => 'simulator',
        'sepa.participant_bic'            => 'FINALT21XXX',
        'sepa.bank_code'                  => '12345',
        'sepa.finventi.vop.directory'     => true,
        'sepa.finventi.tenant_id'         => 'tenant1',
        'sepa.finventi.vop.client_secret' => 'vop-secret-1',
        'sepa.finventi.environment'       => 'sandbox',
    ]);
    $this->app['env'] = 'production';

    try {
        $check = sepaOpsCheck('sepa.finventi.vop_directory');
    } finally {
        $this->app['env'] = 'testing';
    }

    expect($check['result'])->toBe('FAIL')
        ->and($check['detail'])->toContain('sandbox');
});

it('passes the Finventi name list with its credentials', function (): void {
    config([
        'sepa.enabled'                    => true,
        'sepa.transport'                  => 'simulator',
        'sepa.participant_bic'            => 'FINALT21XXX',
        'sepa.bank_code'                  => '12345',
        'sepa.finventi.vop.directory'     => true,
        'sepa.finventi.tenant_id'         => 'tenant1',
        'sepa.finventi.vop.client_secret' => 'vop-secret-1',
    ]);

    expect(sepaOpsCheck('sepa.finventi.vop_directory')['result'])->toBe('PASS');
});

/**
 * The settings of a working Finventi transport, for the checks of its
 * optional parts.
 *
 * @param array<string, mixed> $extra
 */
function sepaFinventiConfig(array $extra = []): void
{
    config(array_merge([
        'sepa.enabled'                => true,
        'sepa.transport'              => 'finventi',
        'sepa.participant_bic'        => 'FINALT21XXX',
        'sepa.bank_code'              => '12345',
        'sepa.finventi.tenant_id'     => 'tenant1',
        'sepa.finventi.client_id'     => 'api-sepa-gateway-client',
        'sepa.finventi.client_secret' => 'secret-1',
        'sepa.finventi.environment'   => 'production',
        'sepa.finventi.auth_url'      => 'https://auth.finventi.com',
        'sepa.finventi.api_url'       => 'https://api.pgw.finventi.com',
    ], $extra));
}

it('skips the Finventi signing and account checks while they are not configured', function (): void {
    sepaFinventiConfig();

    expect(sepaOpsCheck('sepa.finventi.signing')['result'])->toBe('SKIP')
        ->and(sepaOpsCheck('sepa.finventi.accounts')['result'])->toBe('SKIP');
});

it('fails Finventi signing with only half of the signing client, or with the payment client', function (): void {
    sepaFinventiConfig(['sepa.finventi.signing_client_id' => 'api-signing-client', 'sepa.finventi.signing_client_secret' => '']);
    expect(sepaOpsCheck('sepa.finventi.signing')['result'])->toBe('FAIL');

    sepaFinventiConfig(['sepa.finventi.signing_client_id' => 'api-sepa-gateway-client', 'sepa.finventi.signing_client_secret' => 'sign-secret']);
    $check = sepaOpsCheck('sepa.finventi.signing');
    expect($check['result'])->toBe('FAIL')
        ->and($check['detail'])->toContain('different');

    sepaFinventiConfig(['sepa.finventi.signing_client_id' => 'api-signing-client', 'sepa.finventi.signing_client_secret' => 'sign-secret']);
    expect(sepaOpsCheck('sepa.finventi.signing')['result'])->toBe('PASS');
});

it('fails Finventi account registration when SEPA does not run on Finventi', function (): void {
    sepaFinventiConfig(['sepa.finventi.register_accounts' => true]);
    expect(sepaOpsCheck('sepa.finventi.accounts')['result'])->toBe('PASS');

    sepaFinventiConfig(['sepa.finventi.register_accounts' => true, 'sepa.transport' => 'centrolink']);
    expect(sepaOpsCheck('sepa.finventi.accounts')['result'])->toBe('FAIL');
});

describe('the deployment check of the three imported lists', function (): void {
    beforeEach(function (): void {
        config([
            'sepa.enabled'                   => true,
            'sepa.transport'                 => 'simulator',
            'sepa.participant_bic'           => 'FINALT21XXX',
            'sepa.bank_code'                 => '12345',
            'sepa.screening.provider'        => 'eu',
            'sepa.screening.lists'           => ['eu', 'un', 'lt'],
            'sepa.screening.eu.min_entities' => 1,
            'sepa.screening.un.min_entities' => 1,
        ]);
        app(App\Domain\Sepa\Screening\EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));
        app(App\Domain\Sepa\Screening\UnSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/un-sc-sample.xml'));
    });

    it('fails while one list was never imported, and passes when all three are fresh', function (): void {
        $missing = sepaOpsCheck('sepa.screening');
        expect($missing['result'])->toBe('FAIL')
            ->and($missing['detail'])->toContain('No list of the Financial Crime Investigation Service has been imported yet')
            ->and($missing['detail'])->toContain('sepa:sanctions-import --list=lt');

        app(App\Domain\Sepa\Screening\LtSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/lt-fntt-sample.xml'));

        $fresh = sepaOpsCheck('sepa.screening');
        expect($fresh['result'])->toBe('PASS')
            ->and($fresh['detail'])->toContain('European Union sanctions list')
            ->and($fresh['detail'])->toContain('United Nations sanctions list')
            ->and($fresh['detail'])->toContain('list of the Financial Crime Investigation Service');
    });

    it('fails an unknown list name', function (): void {
        config(['sepa.screening.lists' => ['eu', 'un', 'xx']]);

        $check = sepaOpsCheck('sepa.screening');
        expect($check['result'])->toBe('FAIL')
            ->and($check['detail'])->toContain('SEPA_SANCTIONS_LISTS names a list that does not exist: xx.');
    });

    it('fails in production when a list is left out, and only warns elsewhere', function (): void {
        config(['sepa.screening.lists' => ['eu', 'un']]);

        $elsewhere = sepaOpsCheck('sepa.screening');
        expect($elsewhere['result'])->toBe('WARN')
            ->and($elsewhere['detail'])->toContain('SEPA_SANCTIONS_LISTS leaves out lt');

        $this->app['env'] = 'production';
        expect(sepaOpsCheck('sepa.screening')['result'])->toBe('FAIL');
    });

    it('does not require the OpenSanctions data, and fails when it is chosen without the delivery token', function (): void {
        app(App\Domain\Sepa\Screening\LtSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/lt-fntt-sample.xml'));
        $this->app['env'] = 'production';
        expect(sepaOpsCheck('sepa.screening')['result'])->toBe('PASS');

        config([
            'sepa.screening.lists'           => ['eu', 'un', 'lt', 'os'],
            'sepa.screening.os.min_entities' => 1,
            'sepa.screening.os.token'        => '',
        ]);
        app(App\Domain\Sepa\Screening\OpenSanctionsImporter::class)->importFile(base_path('tests/Fixtures/sepa/opensanctions-sample.ftm.json'));

        $check = sepaOpsCheck('sepa.screening');
        expect($check['result'])->toBe('FAIL')
            ->and($check['detail'])->toContain('SEPA_SANCTIONS_LISTS names os, but SEPA_OPENSANCTIONS_TOKEN is empty.');

        config(['sepa.screening.os.token' => 'a-delivery-token']);
        $fresh = sepaOpsCheck('sepa.screening');
        expect($fresh['result'])->toBe('PASS')
            ->and($fresh['detail'])->toContain('OpenSanctions data')
            ->and($fresh['detail'])->not->toContain('a-delivery-token');
    });
});
