<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SepaSanctionsDesignationResource\Pages;

use App\Domain\Sepa\Models\SepaSanctionsDesignation;
use App\Domain\Sepa\Screening\ManualDesignations;
use App\Filament\Admin\Resources\SepaPaymentResource;
use App\Filament\Admin\Resources\SepaSanctionsDesignationResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListSepaSanctionsDesignations extends ListRecords
{
    protected static string $resource = SepaSanctionsDesignationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('add')
                ->label('Enter a designation')
                ->icon('heroicon-o-plus')
                ->modalHeading('Enter a designation from the Official Journal')
                ->modalDescription('Use this when a new designation is published before the European Union list carries it. Every payment is screened against it at once, and every customer is checked against it within a minute.')
                ->form([
                    Radio::make('subject_type')->label('Who is listed')->options(SepaSanctionsDesignation::TYPES)->default(SepaSanctionsDesignation::PERSON)->required(),
                    Textarea::make('names')->label('The names, one on each line')->helperText('Enter the name and every alias the designation gives.')->required()->rows(4),
                    TextInput::make('birth_dates')->label('Birth dates')->helperText(ManualDesignations::BIRTH_DATE_HELP . ' Leave it empty when the designation gives none.')->maxLength(1000),
                    TextInput::make('reference')->label('The Official Journal reference')->required()->maxLength(300),
                    Textarea::make('note')->label('Note')->maxLength(2000),
                ])
                ->action(fn (array $data) => SepaSanctionsDesignationResource::attempt(function () use ($data): void {
                    $names = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $data['names']) ?: []), fn (string $name): bool => $name !== ''));
                    app(ManualDesignations::class)->add(
                        SepaPaymentResource::operator(),
                        (string) $data['subject_type'],
                        $names,
                        isset($data['birth_dates']) ? (string) $data['birth_dates'] : null,
                        (string) $data['reference'],
                        isset($data['note']) ? (string) $data['note'] : null,
                    );
                    Notification::make()->title('The entry is in force. Every customer is checked against it within a minute.')->success()->send();
                })),
        ];
    }
}
