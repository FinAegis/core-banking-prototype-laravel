<?php

declare(strict_types=1);

use App\Domain\CardIssuance\Models\Cardholder;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The shorter card form (v7.20.8) no longer asks for the date of birth or the
 * address. The data migration deletes the values that earlier Lepo applicants
 * gave, from the cardholders table and from Telescope's records of failed
 * cardholder requests, and Telescope no longer records that request.
 */

function forgetOldDetailsMigration(): void
{
    /** @var Migration $migration */
    $migration = require base_path('database/migrations/2026_12_17_120000_forget_old_lepo_cardholder_birthday_and_address.php');
    if (method_exists($migration, 'up')) {
        $migration->up();
    }
}

function forgetOldDetailsHolder(string $provider): Cardholder
{
    $holder = new Cardholder();
    $holder->user_id = (string) User::factory()->create()->id;
    $holder->provider = $provider;
    $holder->first_name = 'Jane';
    $holder->last_name = 'Smith';
    $holder->kyc_status = 'approved';
    $holder->issuer_cardholder_id = Str::uuid()->toString();
    $holder->shipping_address_line1 = 'Gedimino pr. 1';
    $holder->shipping_address_line2 = 'Flat 2';
    $holder->shipping_city = 'Vilnius';
    $holder->shipping_state = 'Vilniaus';
    $holder->shipping_postal_code = 'LT-01103';
    $holder->shipping_country = 'LT';
    $holder->verification_data = [
        'date_of_birth' => '1990-01-02',
        'nationality'   => 'LT',
        'questionnaire' => ['occupation' => 'engineer'],
    ];
    // saveQuietly: a row written before the shorter form, as it is stored today.
    $holder->saveQuietly();

    return $holder;
}

/**
 * @param  array<string, mixed>  $content
 */
function forgetOldDetailsTelescopeEntry(string $batch, string $type, array $content): string
{
    $uuid = Str::uuid()->toString();
    DB::table('telescope_entries')->insert([
        'uuid'                    => $uuid,
        'batch_id'                => $batch,
        'family_hash'             => null,
        'should_display_on_index' => true,
        'type'                    => $type,
        'content'                 => (string) json_encode($content),
        'created_at'              => now(),
    ]);
    DB::table('telescope_entries_tags')->insert(['entry_uuid' => $uuid, 'tag' => 'Auth:1']);

    return $uuid;
}

it('deletes the date of birth and the address of Lepo cardholders', function (): void {
    $lepo = forgetOldDetailsHolder('lepo');

    forgetOldDetailsMigration();

    $lepo = Cardholder::query()->findOrFail($lepo->id);
    expect($lepo->shipping_address_line1)->toBeNull()
        ->and($lepo->shipping_address_line2)->toBeNull()
        ->and($lepo->shipping_city)->toBeNull()
        ->and($lepo->shipping_state)->toBeNull()
        ->and($lepo->shipping_postal_code)->toBeNull()
        ->and($lepo->verification_data)->not->toHaveKey('date_of_birth');
});

it('keeps what the shorter card form still asks for', function (): void {
    $lepo = forgetOldDetailsHolder('lepo');

    forgetOldDetailsMigration();

    $lepo = Cardholder::query()->findOrFail($lepo->id);
    expect($lepo->shipping_country)->toBe('LT')
        ->and($lepo->first_name)->toBe('Jane')
        ->and($lepo->verification_data['nationality'] ?? null)->toBe('LT')
        ->and($lepo->verification_data['questionnaire'] ?? null)->toBe(['occupation' => 'engineer']);
});

it('leaves cardholders of other card providers alone', function (): void {
    $finCard = forgetOldDetailsHolder('fincard');

    forgetOldDetailsMigration();

    $finCard = Cardholder::query()->findOrFail($finCard->id);
    expect($finCard->shipping_address_line1)->toBe('Gedimino pr. 1')
        ->and($finCard->verification_data['date_of_birth'] ?? null)->toBe('1990-01-02');
});

it('can run twice', function (): void {
    $lepo = forgetOldDetailsHolder('lepo');

    forgetOldDetailsMigration();
    forgetOldDetailsMigration();

    expect(Cardholder::query()->findOrFail($lepo->id)->shipping_city)->toBeNull();
});

it('works on the database that holds the table, whatever the tenant connection points to', function (): void {
    $lepo = forgetOldDetailsHolder('lepo');
    config([
        'database.connections.tenant'           => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'database.force_real_tenant_connection' => true,
    ]);
    DB::purge('tenant');

    try {
        forgetOldDetailsMigration();
    } finally {
        config(['database.force_real_tenant_connection' => false]);
    }

    $row = DB::table('cardholders')->where('id', $lepo->id)->first();
    expect($row)->not->toBeNull()
        ->and(data_get($row, 'shipping_city'))->toBeNull();
});

it('deletes Telescope records of cardholder requests on both API hosts', function (): void {
    $onMainHost = forgetOldDetailsTelescopeEntry('7f1c2a4e-1b2c-4d3e-8f40-000000000001', 'request', ['method' => 'POST', 'uri' => '/api/v1/cards/cardholder', 'payload' => ['birthday' => '1990-01-02']]);
    $sameRequestError = forgetOldDetailsTelescopeEntry('7f1c2a4e-1b2c-4d3e-8f40-000000000001', 'exception', ['class' => 'RuntimeException', 'message' => 'failed']);
    $onApiHost = forgetOldDetailsTelescopeEntry('7f1c2a4e-1b2c-4d3e-8f40-000000000002', 'request', ['method' => 'POST', 'uri' => '/v1/cards/cardholder?x=1', 'payload' => ['address' => 'Gedimino pr. 1']]);

    forgetOldDetailsMigration();

    expect(DB::table('telescope_entries')->whereIn('uuid', [$onMainHost, $sameRequestError, $onApiHost])->count())->toBe(0)
        ->and(DB::table('telescope_entries_tags')->whereIn('entry_uuid', [$onMainHost, $sameRequestError, $onApiHost])->count())->toBe(0);
});

it('keeps Telescope records of other requests', function (): void {
    $status = forgetOldDetailsTelescopeEntry('7f1c2a4e-1b2c-4d3e-8f40-000000000003', 'request', ['method' => 'GET', 'uri' => '/api/v1/cards/cardholder', 'payload' => []]);
    $other = forgetOldDetailsTelescopeEntry('7f1c2a4e-1b2c-4d3e-8f40-000000000004', 'request', ['method' => 'POST', 'uri' => '/api/v1/cards/cardholder-notes', 'payload' => []]);

    forgetOldDetailsMigration();

    expect(DB::table('telescope_entries')->whereIn('uuid', [$status, $other])->count())->toBe(2);
});

it('keeps the cardholder request out of Telescope on both API hosts', function (): void {
    $ignored = (array) config('telescope.ignore_paths');

    expect(Request::create('https://zelta.example/api/v1/cards/cardholder', 'POST')->is(...$ignored))->toBeTrue()
        ->and(Request::create('https://api.zelta.example/v1/cards/cardholder', 'POST')->is(...$ignored))->toBeTrue()
        ->and(Request::create('https://zelta.example/api/v1/cards/onboarding', 'GET')->is(...$ignored))->toBeFalse();
});

it('drops a stale date of birth when a Lepo cardholder is saved again', function (): void {
    $lepo = forgetOldDetailsHolder('lepo');
    $stale = Cardholder::query()->findOrFail($lepo->id);

    forgetOldDetailsMigration();

    $data = $stale->verification_data ?? [];
    $data['lepo_kyc_status'] = 'APPROVED';
    $stale->forceFill(['verification_data' => $data])->save();

    $fresh = Cardholder::query()->findOrFail($lepo->id);
    expect($fresh->verification_data)->not->toHaveKey('date_of_birth')
        ->and($fresh->verification_data['lepo_kyc_status'] ?? null)->toBe('APPROVED');
});

it('keeps no address on a Lepo cardholder that is saved with one', function (): void {
    $lepo = forgetOldDetailsHolder('lepo');

    $lepo->forceFill(['shipping_city' => 'Kaunas', 'kyc_status' => 'pending'])->save();

    $fresh = Cardholder::query()->findOrFail($lepo->id);
    expect($fresh->shipping_address_line1)->toBeNull()
        ->and($fresh->shipping_city)->toBeNull()
        ->and($fresh->shipping_postal_code)->toBeNull()
        ->and($fresh->shipping_country)->toBe('LT')
        ->and($fresh->verification_data)->not->toHaveKey('date_of_birth');
});

it('keeps the date of birth of other card providers when they save', function (): void {
    $finCard = forgetOldDetailsHolder('fincard');

    $finCard->forceFill(['kyc_status' => 'verified'])->save();

    expect(Cardholder::query()->findOrFail($finCard->id)->verification_data['date_of_birth'] ?? null)->toBe('1990-01-02');
});
