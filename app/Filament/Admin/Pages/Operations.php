<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Domain\Monitoring\Operations\CheckStatus;
use App\Domain\Monitoring\Operations\OperationsCheck;
use App\Domain\Monitoring\Operations\OperationsStatus;
use Filament\Pages\Page;

/**
 * Admin → System → Operations: the same checks the external monitor asks
 * for through GET /api/v1/ops/health, with a sentence on each.
 */
class Operations extends Page
{
    use \App\Filament\Admin\Traits\RespectsModuleVisibility;

    protected static ?string $navigationIcon = 'heroicon-o-heart';

    protected static ?string $navigationGroup = 'System';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Operations';

    protected static string $view = 'filament.admin.pages.operations';

    /** @var list<OperationsCheck>|null The checks of this request, run once. */
    private ?array $checked = null;

    /**
     * @return list<OperationsCheck>
     */
    public function getChecksProperty(): array
    {
        return $this->checked ??= app(OperationsStatus::class)->checks();
    }

    public function getOverallProperty(): CheckStatus
    {
        return OperationsStatus::overall($this->getChecksProperty());
    }
}
