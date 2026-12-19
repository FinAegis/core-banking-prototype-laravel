<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SepaBusinessCustomerResource\Pages;

use App\Filament\Admin\Resources\SepaBusinessCustomerResource;
use Filament\Resources\Pages\ListRecords;

class ListSepaBusinessCustomers extends ListRecords
{
    protected static string $resource = SepaBusinessCustomerResource::class;
}
