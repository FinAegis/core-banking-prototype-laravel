<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SepaPaymentResource\Pages;

use App\Filament\Admin\Resources\SepaPaymentResource;
use Filament\Resources\Pages\ListRecords;

class ListSepaPayments extends ListRecords
{
    protected static string $resource = SepaPaymentResource::class;
}
