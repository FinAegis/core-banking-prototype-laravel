<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\AgentProtocol\Services\RegulatoryReportingService;
use App\Domain\Compliance\Services\RegulatoryReportingService as ComplianceReportingService;
use App\Domain\Governance\Models\Vote;
use App\Domain\Treasury\Models\PortfolioSnapshot;
use App\Filament\Admin\Resources\PortfolioSnapshotResource\Pages\ListPortfolioSnapshots;
use App\Filament\Admin\Resources\VoteResource\Pages\ListVotes;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

function jsonQueriesAdmin(): User
{
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus(true);

    return User::factory()->withAdminRole()->createOne();
}

function jsonQueriesSnapshot(string $name, int|float $value): PortfolioSnapshot
{
    $snapshot = new PortfolioSnapshot();
    $snapshot->forceFill([
        'aggregate_uuid'    => (string) Str::uuid(),
        'aggregate_version' => 1,
        'state'             => ['name' => $name, 'totalValue' => $value, 'status' => 'active'],
        'created_at'        => now(),
    ])->save();

    return $snapshot;
}

it('sorts portfolio snapshots by their value as a number, and finds them by name', function (): void {
    $this->actingAs(jsonQueriesAdmin());
    [$nine, $hundred, $twenty] = [jsonQueriesSnapshot('Growth', 9), jsonQueriesSnapshot('Income', 100.5), jsonQueriesSnapshot('Balanced', 20)];

    Livewire::test(ListPortfolioSnapshots::class)
        ->sortTable('state.totalValue')
        ->assertCanSeeTableRecords([$nine, $twenty, $hundred], inOrder: true)
        ->sortTable('state.totalValue', 'desc')
        ->assertCanSeeTableRecords([$hundred, $twenty, $nine], inOrder: true)
        ->searchTable('Incom')
        ->assertCanSeeTableRecords([$hundred])
        ->assertCanNotSeeTableRecords([$nine, $twenty]);
});

it('lists only the votes without power or without a choice as invalid', function (): void {
    $this->actingAs(jsonQueriesAdmin());
    $valid = Vote::factory()->create(['voting_power' => 5, 'selected_options' => ['yes'], 'voted_at' => now()]);
    // The votes about a basket are kept by asset, not as a list.
    $basket = Vote::factory()->create(['voting_power' => 5, 'selected_options' => ['allocations' => ['USD' => 100]], 'voted_at' => now()]);
    $powerless = Vote::factory()->create(['voting_power' => 0, 'selected_options' => ['yes'], 'voted_at' => now()]);
    $empty = Vote::factory()->create(['voting_power' => 5, 'selected_options' => [], 'voted_at' => now()]);
    $old = Vote::factory()->create(['voting_power' => 5, 'selected_options' => [], 'voted_at' => now()->subMonth()]);

    Livewire::test(ListVotes::class)
        ->filterTable('invalid_votes')
        ->assertCanSeeTableRecords([$powerless, $empty, $old])
        ->assertCanNotSeeTableRecords([$valid, $basket])
        // Both filters apply, not one or the other.
        ->filterTable('recent_votes')
        ->assertCanSeeTableRecords([$powerless, $empty])
        ->assertCanNotSeeTableRecords([$valid, $basket, $old]);
});

it('treats a reversal reason of null as no reason', function (): void {
    $account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    $make = fn (array $metadata): TransactionProjection => TransactionProjection::factory()->create([
        'account_uuid'          => $account->uuid,
        'subtype'               => null,
        'parent_transaction_id' => null,
        'metadata'              => $metadata,
    ]);
    $reversal = $make(['reversal_reason' => 'posted twice']);
    $ordinary = $make(['reversal_reason' => null]);
    $make(['note' => 'rent']);

    Sanctum::actingAs($this->user, ['read', 'write', 'delete']);

    $this->getJson("/api/transactions/reversals/rev_{$reversal->uuid}/status")->assertOk();
    $this->getJson("/api/transactions/reversals/rev_{$ordinary->uuid}/status")->assertNotFound();
    $this->getJson("/api/accounts/{$account->uuid}/transactions/reversals")
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

it('shows a payment in the history of the payer and of the payee', function (): void {
    $payer = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    $payee = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    DB::table('stored_events')->insert([
        'aggregate_uuid'    => (string) Str::uuid(),
        'aggregate_version' => 1,
        'event_version'     => 1,
        'event_class'       => 'App\Domain\Account\Events\MoneyTransferred',
        'event_properties'  => json_encode(['from_uuid' => $payer->uuid, 'to_uuid' => $payee->uuid, 'money' => ['amount' => 700]]),
        'meta_data'         => '{}',
        'created_at'        => now(),
    ]);

    Sanctum::actingAs($this->user, ['read', 'write', 'delete']);

    foreach ([[$payer, 'sent'], [$payee, 'received']] as [$account, $direction]) {
        $this->getJson("/api/bian/payment-initiation/{$account->uuid}/payment-history/retrieve")
            ->assertOk()
            ->assertJsonPath('paymentHistoryRecord.paymentCount', 1)
            ->assertJsonPath('paymentHistoryRecord.payments.0.paymentDirection', $direction)
            ->assertJsonPath('paymentHistoryRecord.payments.0.paymentAmount', 700);
    }
});

it('adds up the amounts of the reports of agents', function (): void {
    $report = fn (string $type, array $data) => (new ReflectionMethod(RegulatoryReportingService::class, 'storeReport'))
        ->invoke(app(RegulatoryReportingService::class), $type, null, $data);
    $statistics = fn (string $method): array => (new ReflectionMethod(RegulatoryReportingService::class, $method))
        ->invoke(app(RegulatoryReportingService::class), now()->subDay(), now()->addDay());

    expect($statistics('getCtrStatistics'))->toMatchArray(['total' => 0, 'total_amount' => null]);

    $report('SAR', ['total_suspicious_amount' => 1250.5]);
    $report('SAR', ['total_suspicious_amount' => 100]);
    $report('SAR', []);
    $report('CTR', ['summary' => ['total_amount' => 20000]]);

    expect($statistics('getSarStatistics'))->toMatchArray(['total' => 3, 'total_amount' => 1350.5])
        ->and($statistics('getCtrStatistics'))->toMatchArray(['total' => 1, 'total_amount' => 20000.0]);
});

it('finds an account with more than ten movements in a day', function (): void {
    $busy = (string) Str::uuid();
    $quiet = (string) Str::uuid();
    foreach ([[$busy, 11], [$quiet, 10]] as [$account, $movements]) {
        foreach (range(1, $movements) as $version) {
            DB::table('stored_events')->insert([
                'aggregate_uuid'    => $account,
                'aggregate_version' => $version,
                'event_version'     => 1,
                'event_class'       => 'App\Domain\Account\Events\MoneyAdded',
                'event_properties'  => '{"money":{"amount":100}}',
                'meta_data'         => '{}',
                'created_at'        => now()->subMinutes($version),
            ]);
        }
    }

    $service = app(ComplianceReportingService::class);
    $patterns = (new ReflectionMethod($service, 'detectSuspiciousPatterns'))->invoke($service, now()->subDay(), now()->addMinute());
    $rapid = $patterns->where('pattern_type', 'rapid_transactions');

    expect($rapid->pluck('account_uuid')->all())->toBe([$busy])
        ->and((int) $rapid->first()['transaction_count'])->toBe(11);
});
