<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\ReconciliationReportResource\Pages;

use App\Domain\Custodian\Services\DailyReconciliationService;
use App\Filament\Admin\Resources\ReconciliationReportResource;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Throwable;

/**
 * The daily reconciliation reports. reconciliation:daily writes one JSON file
 * a day to storage/app/reconciliation; there is no table, so this is a plain
 * page and not a Filament list page (that one needs a database query and
 * answered 500).
 */
class ListReconciliationReports extends Page
{
    protected static string $resource = ReconciliationReportResource::class;

    protected static string $view = 'filament.admin.resources.reconciliation-reports';

    protected static ?string $title = 'Reconciliation Reports';

    /** How many daily reports the page shows. */
    private const SHOWN = 60;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('run_reconciliation')
                ->label('Run Reconciliation')
                ->icon('heroicon-m-play')
                ->requiresConfirmation()
                ->modalHeading('Run Daily Reconciliation')
                ->modalDescription('This reconciles the balance of every account. It can take several minutes.')
                ->action(function (): void {
                    try {
                        app(DailyReconciliationService::class)->performDailyReconciliation();
                        Notification::make()->title('The reconciliation finished.')->success()->send();
                    } catch (Throwable $e) {
                        report($e);
                        Notification::make()->title('The reconciliation failed.')->body($e->getMessage())->danger()->send();
                    }
                }),
        ];
    }

    /**
     * The stored reports, newest first.
     *
     * @return list<array{summary: array<string, mixed>, discrepancies: list<array<string, mixed>>, recommendations: list<mixed>}>
     */
    public function reports(): array
    {
        $files = glob(storage_path('app/reconciliation/reconciliation-*.json')) ?: [];
        rsort($files);

        $reports = [];
        foreach (array_slice($files, 0, self::SHOWN) as $file) {
            $content = json_decode((string) file_get_contents($file), true);
            if (! is_array($content) || ! is_array($content['summary'] ?? null)) {
                continue;
            }
            $reports[] = [
                'summary'         => $content['summary'],
                'discrepancies'   => array_values(array_filter(is_array($content['discrepancies'] ?? null) ? $content['discrepancies'] : [], 'is_array')),
                'recommendations' => array_values(is_array($content['recommendations'] ?? null) ? $content['recommendations'] : []),
            ];
        }

        return $reports;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public static function duration(array $summary): string
    {
        $seconds = (int) round(abs((float) ($summary['duration_minutes'] ?? 0)) * 60);

        return $seconds < 60 ? "{$seconds} s" : intdiv($seconds, 60) . ' min ' . ($seconds % 60) . ' s';
    }
}
