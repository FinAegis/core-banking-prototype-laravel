<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SepaApprovalResource\Pages;

use App\Filament\Admin\Resources\SepaApprovalResource;
use Filament\Resources\Pages\ListRecords;

class ListSepaApprovals extends ListRecords
{
    protected static string $resource = SepaApprovalResource::class;
}
