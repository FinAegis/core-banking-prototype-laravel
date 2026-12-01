<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\CardApplicantResource\Pages;

use App\Filament\Admin\Resources\CardApplicantResource;
use Filament\Resources\Pages\ListRecords;

class ListCardApplicants extends ListRecords
{
    protected static string $resource = CardApplicantResource::class;
}
