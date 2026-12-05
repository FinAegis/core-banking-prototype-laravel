<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\ReconciliationReportResource\Pages;
use Filament\Resources\Resource;

class ReconciliationReportResource extends Resource
{
    use \App\Filament\Admin\Traits\RespectsModuleVisibility;

    // No model: the reports are JSON files (see ListReconciliationReports).
    protected static ?string $model = null;

    protected static ?string $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static ?string $navigationGroup = 'Banking';

    protected static ?int $navigationSort = 6;

    protected static ?string $navigationLabel = 'Reconciliation Reports';

    public static function getModelLabel(): string
    {
        return 'Reconciliation Report';
    }

    public static function getPluralModelLabel(): string
    {
        return 'Reconciliation Reports';
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListReconciliationReports::route('/'),
        ];
    }
}
