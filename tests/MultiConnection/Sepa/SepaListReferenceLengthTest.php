<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Sepa;

use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaSanctionsDesignation;
use App\Domain\Sepa\Screening\EuSanctionsListImporter;
use App\Domain\Sepa\Screening\LtSanctionsListImporter;
use App\Domain\Sepa\Screening\OpenSanctionsImporter;
use App\Domain\Sepa\Screening\UnSanctionsListImporter;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Models\User;
use Illuminate\Support\Str;

// With the European Union, United Nations and Lithuanian lists, the
// OpenSanctions data and an entry by hand, the reference a customer's result
// is stored with is longer than one list's. SQLite never enforces the column length; MySQL in strict mode
// refuses a longer value, and every customer check would fail.
it('stores the reference of four imported lists and the entries by hand', function (): void {
    config([
        'sepa.enabled'                   => true,
        'sepa.screening.provider'        => 'eu',
        'sepa.screening.lists'           => ['eu', 'un', 'lt', 'os'],
        'sepa.screening.os.min_entities' => 1,
        'sepa.screening.eu.min_entities' => 1,
        'sepa.screening.un.min_entities' => 1,
    ]);
    app(EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));
    app(UnSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/un-sc-sample.xml'));
    app(LtSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/lt-fntt-sample.xml'));
    app(OpenSanctionsImporter::class)->importFile(base_path('tests/Fixtures/sepa/opensanctions-sample.ftm.json'));
    SepaSanctionsDesignation::query()->create([
        'uuid'         => (string) Str::uuid(),
        'subject_type' => SepaSanctionsDesignation::PERSON,
        'names'        => ['Petras Pavyzdinis'],
        'reference'    => 'Government Resolution No. 770 of 14 October 2026',
        'source'       => SepaSanctionsDesignation::NATIONAL_LIST,
    ]);

    $ref = app(CustomerScreening::class)->listRef();
    expect($ref)->toBeString()->and(strlen((string) $ref))->toBeGreaterThan(160);

    $user = User::factory()->create();
    SepaCustomerScreening::query()->create(['user_id' => $user->id, 'list_ref' => $ref, 'status' => 'clear', 'checked_at' => now()]);

    expect(SepaCustomerScreening::query()->where('list_ref', $ref)->count())->toBe(1);
});
