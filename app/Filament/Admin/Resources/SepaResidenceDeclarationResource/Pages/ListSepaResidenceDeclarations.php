<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SepaResidenceDeclarationResource\Pages;

use App\Filament\Admin\Resources\SepaResidenceDeclarationResource;
use Filament\Resources\Pages\ListRecords;

class ListSepaResidenceDeclarations extends ListRecords
{
    protected static string $resource = SepaResidenceDeclarationResource::class;
}
