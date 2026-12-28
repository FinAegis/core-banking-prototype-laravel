<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\MoneyHistory;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Asset\Models\Asset;
use App\Domain\Asset\Models\ExchangeRate;
use App\Domain\Compliance\Services\RegulatoryReportingService;
use App\Domain\Regulatory\Models\RegulatoryReport;
use App\Domain\Regulatory\Services\EnhancedRegulatoryReportingService;
use App\Filament\Admin\Resources\AccountResource\Widgets\RecentTransactionsChart;
use App\Filament\Admin\Resources\AccountResource\Widgets\SystemHealthWidget;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
 * Every movement here is booked by the ledger, the only writer of balances,
 * so these tests read what production has. No history row is written by hand.
 */

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    foreach (['USD' => 2, 'EUR' => 2, 'BTC' => 8, 'XTS' => 2] as $code => $precision) {
        Asset::query()->firstOrCreate(['code' => $code], ['name' => $code, 'type' => $code === 'BTC' ? 'crypto' : 'fiat', 'precision' => $precision, 'is_active' => true]);
    }
    $this->owner = User::factory()->create();
    $this->account = Account::factory()->forUser($this->owner)->create();
    $this->other = Account::factory()->forUser(User::factory()->create())->create();
});

/** @param list<PostingLeg> $legs */
function bookMovement(string $kind, array $legs): string
{
    return app(LedgerPostingService::class)->post(new PostingRequest('history_test:' . Str::uuid(), $kind, $legs))->uuid;
}

function bookDeposit(Account $account, int $amount, string $asset = 'USD'): string
{
    return bookMovement('deposit', [new PostingLeg($account->uuid, $asset, $amount, 'deposit', 'Deposit')]);
}

function bookWithdrawal(Account $account, int $amount, string $asset = 'USD'): string
{
    return bookMovement('withdrawal', [new PostingLeg($account->uuid, $asset, -$amount, 'withdrawal', 'Withdrawal')]);
}

function bookTransfer(Account $from, Account $to, int $amount, string $asset = 'USD'): string
{
    return bookMovement('transfer', [
        new PostingLeg($from->uuid, $asset, -$amount, 'transfer_out', 'Transfer out', $to->uuid),
        new PostingLeg($to->uuid, $asset, $amount, 'transfer_in', 'Transfer in', $from->uuid),
    ]);
}

function bookConversion(Account $account, int $from, int $to): string
{
    return bookMovement('conversion', [
        new PostingLeg($account->uuid, 'USD', -$from, 'transfer_out', 'Converted USD to EUR', null, 'conversion'),
        new PostingLeg($account->uuid, 'EUR', $to, 'transfer_in', 'Converted from USD', null, 'conversion'),
    ]);
}

/** @return array<string, mixed> */
function complianceReport(string $file): array
{
    return (array) json_decode((string) Storage::get($file), true);
}

describe('account history', function (): void {
    it('lists the movements of the account, newest first', function (): void {
        $this->travelTo('2026-12-23 10:00:00');
        bookDeposit($this->account, 10000);
        $this->travelTo('2026-12-23 11:00:00');
        bookWithdrawal($this->account, 2000);
        $this->travelTo('2026-12-23 12:00:00');
        bookTransfer($this->account, $this->other, 700);
        $this->travelTo('2026-12-23 13:00:00');
        bookDeposit($this->account, 5000000, 'BTC');

        Sanctum::actingAs($this->owner, ['read', 'write', 'delete']);
        $data = $this->getJson("/api/accounts/{$this->account->uuid}/transactions")->assertOk()->assertJsonPath('meta.total', 4)->json('data');

        expect(array_map(fn (array $row): array => [$row['type'], $row['amount'], $row['asset_code'], $row['description']], $data))->toBe([
            ['credit', 5000000, 'BTC', 'Deposit'],
            ['debit', 700, 'USD', 'Transfer'],
            ['debit', 2000, 'USD', 'Withdrawal'],
            ['credit', 10000, 'USD', 'Deposit'],
        ])
            ->and($data[1]['metadata'])->toBe(['to_account' => $this->other->uuid, 'from_account' => $this->account->uuid])
            ->and($data[0]['hash'])->not->toBeEmpty()
            ->and($data[0]['account_uuid'])->toBe($this->account->uuid);
    });

    it('filters before it cuts the list into pages', function (): void {
        foreach (range(1, 3) as $i) {
            bookDeposit($this->account, 1000);
            bookDeposit($this->account, 100, 'BTC');
        }
        bookWithdrawal($this->account, 500);

        Sanctum::actingAs($this->owner, ['read', 'write', 'delete']);
        $url = "/api/accounts/{$this->account->uuid}/transactions";

        $this->getJson("{$url}?type=credit&asset_code=USD&per_page=2")->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);
        $this->getJson("{$url}?type=debit")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.amount', 500);
    });
});

describe('transfers', function (): void {
    it('shows a transfer to both parties in the right direction', function (): void {
        bookDeposit($this->account, 10000);
        $transfer = bookTransfer($this->account, $this->other, 700);
        bookConversion($this->account, 1000, 900);

        foreach ([[$this->owner, $this->account, 'outgoing', 'sent'], [$this->other->user, $this->other, 'incoming', 'received']] as [$user, $account, $direction, $bian]) {
            Sanctum::actingAs($user, ['read', 'write', 'delete']);

            $this->getJson("/api/accounts/{$account->uuid}/transfers")->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.uuid', $transfer)
                ->assertJsonPath('data.0.from_account_uuid', $this->account->uuid)
                ->assertJsonPath('data.0.to_account_uuid', $this->other->uuid)
                ->assertJsonPath('data.0.amount', 700)
                ->assertJsonPath('data.0.asset_code', 'USD')
                ->assertJsonPath('data.0.direction', $direction);
            $this->getJson("/api/transfers/{$transfer}")->assertOk()
                ->assertJsonPath('data.from_account_uuid', $this->account->uuid)
                ->assertJsonPath('data.to_account_uuid', $this->other->uuid)
                ->assertJsonPath('data.amount', 700);
            $this->getJson("/api/bian/payment-initiation/{$transfer}/retrieve")->assertOk()
                ->assertJsonPath('paymentInitiationTransaction.paymentDetails.payerReference', $this->account->uuid)
                ->assertJsonPath('paymentInitiationTransaction.paymentDetails.payeeReference', $this->other->uuid)
                ->assertJsonPath('paymentInitiationTransaction.paymentDetails.paymentAmount', 700)
                ->assertJsonPath('paymentInitiationTransaction.paymentDetails.paymentCurrency', 'USD');
            $this->getJson("/api/bian/payment-initiation/{$account->uuid}/payment-history/retrieve")->assertOk()
                ->assertJsonPath('paymentHistoryRecord.paymentCount', 1)
                ->assertJsonPath('paymentHistoryRecord.payments.0.paymentReference', $transfer)
                ->assertJsonPath('paymentHistoryRecord.payments.0.paymentDirection', $bian);
        }
    });

    it('hides a transfer from everyone else', function (): void {
        bookDeposit($this->account, 10000);
        $transfer = bookTransfer($this->account, $this->other, 700);

        Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

        $this->getJson("/api/transfers/{$transfer}")->assertNotFound();
        $this->getJson("/api/bian/payment-initiation/{$transfer}/retrieve")->assertNotFound();
        $this->postJson("/api/bian/payment-initiation/{$transfer}/payment-status/request")->assertOk()
            ->assertJsonPath('paymentStatusRecord.paymentStatus', 'not_found')
            ->assertJsonPath('paymentStatusRecord.eventCount', 0);
    });

    it('refuses to change or to repeat a completed payment', function (): void {
        bookDeposit($this->account, 10000);
        $transfer = bookTransfer($this->account, $this->other, 700);
        $cancel = ['paymentStatus' => 'cancelled', 'statusReason' => 'Changed my mind'];

        Sanctum::actingAs($this->owner, ['read', 'write', 'delete']);
        $this->putJson("/api/bian/payment-initiation/{$transfer}/update", $cancel)
            ->assertStatus(409)->assertJsonPath('error', 'PAYMENT_ALREADY_COMPLETED');
        $this->postJson("/api/bian/payment-initiation/{$transfer}/execute", ['executionMode' => 'force'])
            ->assertStatus(409)->assertJsonPath('error', 'PAYMENT_ALREADY_COMPLETED');

        Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);
        $this->putJson("/api/bian/payment-initiation/{$transfer}/update", $cancel)->assertNotFound();
    });

    it('answers not found for a reference that is not an identifier', function (): void {
        Sanctum::actingAs($this->owner, ['read', 'write', 'delete']);

        $this->getJson('/api/transfers/not-a-transfer')->assertNotFound();
        $this->getJson('/api/bian/payment-initiation/not-a-payment/retrieve')->assertNotFound();
    });

    it('reports a booked payment as completed to its parties', function (): void {
        bookDeposit($this->account, 10000);
        $transfer = bookTransfer($this->account, $this->other, 700);

        Sanctum::actingAs($this->owner, ['read', 'write', 'delete']);

        $this->postJson("/api/bian/payment-initiation/{$transfer}/payment-status/request")->assertOk()
            ->assertJsonPath('paymentStatusRecord.paymentStatus', 'completed')
            ->assertJsonPath('paymentStatusRecord.eventCount', 1);
    });
});

it('includes the whole last day in the reports of an account', function (): void {
    $this->travelTo('2026-12-22 15:00:00');
    bookDeposit($this->account, 10000);
    bookTransfer($this->account, $this->other, 700);
    $this->travelTo('2026-12-23 15:00:00');
    bookWithdrawal($this->account, 100);

    Sanctum::actingAs($this->owner, ['read', 'write', 'delete']);
    $range = 'fromDate=2026-12-22&toDate=2026-12-22';

    $this->getJson("/api/bian/current-account/{$this->account->uuid}/transaction-report/retrieve?{$range}")->assertOk()
        ->assertJsonPath('transactionReportRecord.transactionCount', 2);
    $this->getJson("/api/bian/current-account/{$this->account->uuid}/transaction-report/retrieve?transactionType=credit")->assertOk()
        ->assertJsonPath('transactionReportRecord.transactionCount', 1)
        ->assertJsonPath('transactionReportRecord.transactions.0.transactionAmount', 10000);
    $this->getJson("/api/bian/payment-initiation/{$this->account->uuid}/payment-history/retrieve?{$range}")->assertOk()
        ->assertJsonPath('paymentHistoryRecord.paymentCount', 1);
});

describe('compliance reports', function (): void {
    beforeEach(function (): void {
        Storage::fake();
        ExchangeRate::query()->where('to_asset_code', 'USD')->delete();
        foreach (['EUR' => '1.10', 'BTC' => '50000'] as $code => $rate) {
            ExchangeRate::factory()->create(['from_asset_code' => $code, 'to_asset_code' => 'USD', 'rate' => $rate, 'is_active' => true, 'valid_at' => now()->subMinute(), 'expires_at' => now()->addDay()]);
        }
    });

    it('reports a large movement in any currency once', function (): void {
        bookDeposit($this->account, 1500000);
        bookDeposit($this->account, 999999);
        bookDeposit($this->account, 950000, 'EUR');       // 10,450 USD
        bookDeposit($this->account, 900000, 'EUR');       //  9,900 USD
        bookDeposit($this->account, 30000000, 'BTC');     // 15,000 USD
        bookDeposit($this->account, 1500000, 'BTC');      //    750 USD
        bookTransfer($this->account, $this->other, 1200000);
        bookConversion($this->account, 1000000, 900000);

        $report = complianceReport(app(RegulatoryReportingService::class)->generateCTR(now()));

        expect($report['total_transactions'])->toBe(4)
            ->and(collect($report['transactions'])->map(fn (array $row): array => [$row['type'], $row['amount'], $row['currency'], $row['amount_usd']])->all())->toBe([
                ['deposit', 1500000, 'USD', 1500000],
                ['deposit', 950000, 'EUR', 1045000],
                ['deposit', 30000000, 'BTC', 1500000],
                ['transfer_out', 1200000, 'USD', 1200000],
            ])
            ->and($report['transactions'][0]['account_uuid'])->toBe($this->account->uuid)
            ->and($report['unvalued_transactions'])->toBe([]);
    });

    it('names the movements whose value in dollars is unknown', function (): void {
        bookDeposit($this->account, 5000000, 'XTS');

        $report = complianceReport(app(RegulatoryReportingService::class)->generateCTR(now()));

        expect($report['total_transactions'])->toBe(0)
            ->and($report['unvalued_transactions'])->toBe([['currency' => 'XTS', 'transaction_count' => 1]]);
    });

    it('finds the patterns of suspicious activity', function (): void {
        foreach (range(1, 11) as $i) {
            bookDeposit($this->account, 950000);
        }
        foreach (range(1, 5) as $i) {
            bookDeposit($this->other, 200000);
        }

        $report = complianceReport(app(RegulatoryReportingService::class)->generateSARCandidates(now()->subDay(), now()->addMinute()));

        expect(collect($report['patterns'])->map(fn (array $row): array => [$row['pattern_type'], $row['account_uuid'], $row['transaction_count']])->all())->toBe([
            ['rapid_transactions', $this->account->uuid, 11],
            ['threshold_avoidance', $this->account->uuid, 11],
            ['round_numbers', $this->other->uuid, 5],
        ]);
    });

    it('adds up the month in dollars', function (): void {
        bookDeposit($this->account, 1500000);
        bookDeposit($this->account, 100000, 'EUR');
        bookTransfer($this->account, $this->other, 100000);

        $metrics = complianceReport(app(RegulatoryReportingService::class)->generateComplianceSummary(now()))['metrics']['transactions'];

        expect($metrics)->toMatchArray(['total_count' => 3, 'total_volume' => 1710000, 'large_transactions' => 1, 'average_transaction_size' => 570000]);
    });
});

describe('admin widgets', function (): void {
    it('counts booked movements', function (): void {
        $this->travelTo('2026-12-23 10:30:00');
        bookDeposit($this->account, 10000);
        bookWithdrawal($this->account, 100);
        bookTransfer($this->account, $this->other, 700);

        $rate = (new ReflectionMethod(SystemHealthWidget::class, 'getTransactionRate'))->invoke(new SystemHealthWidget());
        $data = (new ReflectionMethod(RecentTransactionsChart::class, 'getTransactionData'))->invoke(new RecentTransactionsChart(), '7d');

        expect($rate)->toBe('3')
            ->and(array_map(intval(...), array_intersect_key($data->last(), ['deposits' => 0, 'withdrawals' => 0, 'transfers' => 0])))
            ->toBe(['deposits' => 1, 'withdrawals' => 1, 'transfers' => 1]);
    });
});

it('shows outgoing money with a minus on the wallet page', function (): void {
    $this->travelTo('2026-12-23 10:00:00');
    bookDeposit($this->account, 10000);
    $this->travelTo('2026-12-23 11:00:00');
    bookWithdrawal($this->account, 2000);
    $this->actingAs($this->owner);

    $rows = app()->call([app(App\Http\Controllers\WalletController::class), 'transactions'])->getData()['transactionRows'];

    expect(array_column($rows, 'amount'))->toBe([-2000, 10000]);
});

describe('wallet page', function (): void {
    it('gives the script a list of the newest movements and their number', function (): void {
        foreach (range(1, 22) as $amount) {
            bookDeposit($this->account, $amount);
        }
        TransactionProjection::factory()->create(['account_uuid' => $this->account->uuid, 'type' => 'deposit', 'status' => 'failed']);

        $page = $this->actingAs($this->owner)->get(route('wallet.transactions'))->assertOk();

        // The list reaches the script as a list, not as a text that holds one.
        $script = Str::between((string) $page->getContent(), 'transactions: ', 'failed:');
        expect($script)->toMatch('/^(JSON\.parse\(|\[)/')
            ->and(str_contains($script, '\\\\u0022'))->toBeFalse();
        $page->assertViewHas('transactionRows', fn (array $rows): bool => count($rows) === 20)
            ->assertViewHas('transactionTotal', 22)
            ->assertDontSee('Transfer from John Doe');
    });
});

describe('periods of the reports', function (): void {
    beforeEach(function (): void {
        Storage::fake();
    });

    it('includes the whole last day in both suspicious activity reports, and names the account', function (): void {
        $this->travelTo('2026-12-22 14:00:00');
        foreach (range(1, 11) as $ignored) {
            bookDeposit($this->account, 100);
        }
        $this->travelTo('2026-12-23 09:00:00');
        Sanctum::actingAs(User::factory()->withAdminRole()->create(), ['read', 'write', 'delete']);
        $period = ['start_date' => '2026-12-22', 'end_date' => '2026-12-22'];

        $this->postJson('/api/regulatory/reports/sar-candidates', $period)->assertOk();
        app(EnhancedRegulatoryReportingService::class)->generateEnhancedSAR(Carbon::parse('2026-12-22'), Carbon::parse('2026-12-22'));

        expect(complianceReport('regulatory/sar/sar_candidates_2026_12_22_2026_12_22.json')['total_candidates'])->toBe(1);
        $enhanced = complianceReport('regulatory/sar/enhanced_sar_2026_12_22_2026_12_22.json');
        $report = RegulatoryReport::query()->sole();
        expect($enhanced['activities'][0]['type'])->toBe('rapid_transactions')
            ->and($enhanced['summary']['risk_distribution']['low'])->toBe(0)
            ->and(data_get($report->entities_included, '0.type'))->toBe('account')
            ->and(data_get($report->entities_included, '0.id'))->toBe($this->account->uuid);
    });

    it('reports the last finished day and month when the schedule gives no date', function (): void {
        $this->travelTo('2026-12-31 14:00:00');
        bookDeposit($this->account, 1500000);
        $this->travelTo('2027-01-01 04:00:00');

        $this->artisan('compliance:generate-reports', ['--type' => 'ctr'])->assertSuccessful();
        $this->artisan('compliance:generate-reports', ['--type' => 'sar'])->assertSuccessful();
        $this->artisan('compliance:generate-reports', ['--type' => 'summary'])->assertSuccessful();

        $files = implode("\n", Storage::allFiles());
        expect(complianceReport('regulatory/ctr/ctr_2026_12_31.json')['total_transactions'] ?? null)->toBe(1)
            ->and($files)->toContain('sar_candidates_2026_12_01_2026_12_31')
            ->and($files)->toContain('2026_12');
    });

    it('reads a moment with its own time zone, and a midnight as a moment', function (): void {
        $this->travelTo('2026-12-22 09:00:00');
        bookDeposit($this->account, 100);
        $found = fn (?string $from, ?string $to): int => MoneyHistory::between(app(MoneyHistory::class)->ofAccount($this->account->uuid), $from, $to)->count();

        expect($found('2026-12-22T10:00:00+02:00', null))->toBe(1)
            ->and($found('2026-12-22T10:00:00', null))->toBe(0)
            ->and($found(null, '2026-12-22'))->toBe(1)
            ->and($found(null, '2026-12-22T00:00:00'))->toBe(0);
    });

    it('leaves movements that did not complete out', function (): void {
        TransactionProjection::factory()->create(['account_uuid' => $this->account->uuid, 'type' => 'deposit', 'status' => 'pending']);

        expect(app(MoneyHistory::class)->ofAccount($this->account->uuid)->count())->toBe(0)
            ->and(app(MoneyHistory::class)->movements()->count())->toBe(0);
    });
});
