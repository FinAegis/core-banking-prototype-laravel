<?php

/**
 * Admin → Banking → Reconciliation Reports lists the daily reports that
 * reconciliation:daily writes to storage/app/reconciliation. The page used to
 * answer 500, because Filament's list page needs a database query.
 */

declare(strict_types=1);

use App\Filament\Admin\Resources\ReconciliationReportResource\Pages\ListReconciliationReports;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->storage = sys_get_temp_dir() . '/recon-test-' . bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->storage . '/app/reconciliation');
    $this->app->useStoragePath($this->storage);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus(true);
    $this->actingAs(User::factory()->withAdminRole()->create());
});

afterEach(function (): void {
    File::deleteDirectory($this->storage);
});

/**
 * @param  list<array<string, mixed>>  $details
 */
function reconReport(string $dir, string $date, int $accounts, int $discrepancies, array $details = []): void
{
    file_put_contents("{$dir}/app/reconciliation/reconciliation-{$date}.json", (string) json_encode([
        'summary' => [
            'date'                     => $date,
            'start_time'               => "{$date}T02:00:12.857604Z",
            'accounts_checked'         => $accounts,
            'discrepancies_found'      => $discrepancies,
            'total_discrepancy_amount' => $discrepancies * 150,
            'status'                   => 'completed',
            'end_time'                 => "{$date}T02:00:12.903629Z",
            'duration_minutes'         => -0.0007670833333333333,
        ],
        'discrepancies'   => $details,
        'recommendations' => [],
        'generated_at'    => "{$date}T02:00:12.903707Z",
    ]));
}

it('lists the stored reports, newest first', function (): void {
    reconReport($this->storage, '2026-12-04', 48, 0);
    reconReport($this->storage, '2026-12-05', 49, 2, [['account_uuid' => 'acc-1', 'asset_code' => 'USD', 'type' => 'balance_mismatch', 'internal_balance' => 1000, 'external_balance' => 850, 'difference' => 150]]);

    Livewire::test(ListReconciliationReports::class)
        ->assertOk()
        ->assertSeeInOrder(['2026-12-05', '49', '2', '$3.00', '2026-12-04', '48'])
        ->assertSee('balance_mismatch');
});

it('says so when there are no reports yet', function (): void {
    Livewire::test(ListReconciliationReports::class)
        ->assertOk()
        ->assertSee('No reconciliation has run yet.');
});

it('answers the admin page over HTTP', function (): void {
    reconReport($this->storage, '2026-12-05', 49, 0);

    $this->get('/admin/reconciliation-reports')->assertOk()->assertSee('2026-12-05');
});
