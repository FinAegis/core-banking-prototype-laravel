<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SepaAccessRequestResource\Pages;

use App\Domain\Sepa\Services\SepaAccessRequests;
use App\Filament\Admin\Resources\SepaAccessRequestResource;
use App\Filament\Admin\Resources\SepaPaymentResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Auth;

class ListSepaAccessRequests extends ListRecords
{
    protected static string $resource = SepaAccessRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('open')
                ->label('Open a request')
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => Auth::user() instanceof User && SepaAccessRequests::isDataProtectionOfficer(Auth::user()))
                ->modalHeading('Open a request for screening records')
                ->modalDescription('Use this when a customer asks for the records we keep about their checks against sanctions lists.')
                ->form([
                    TextInput::make('customer_email')->label('The customer\'s email address')->email()->required(),
                    DatePicker::make('received_on')->label('The day the customer asked')->required()->default(now())->maxDate(now()),
                    Textarea::make('note')->label('Note')->maxLength(2000),
                ])
                ->action(fn (array $data) => SepaAccessRequestResource::attempt(function () use ($data): void {
                    $customer = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $data['customer_email']))])->first();
                    if (! $customer instanceof User) {
                        Notification::make()->title('No customer has this email address.')->danger()->send();

                        return;
                    }
                    app(SepaAccessRequests::class)->open(
                        SepaPaymentResource::operator(),
                        $customer,
                        substr((string) $data['received_on'], 0, 10),
                        isset($data['note']) ? (string) $data['note'] : null,
                    );
                    Notification::make()->title('The request is open. Download the records and propose a decision.')->success()->send();
                })),
        ];
    }
}
