<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SepaSanctionsDesignationResource\Pages;

use App\Domain\Sepa\Models\SepaSanctionsDesignation;
use App\Domain\Sepa\Screening\ManualDesignations;
use App\Filament\Admin\Resources\SepaPaymentResource;
use App\Filament\Admin\Resources\SepaSanctionsDesignationResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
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
                ->modalHeading('Enter a designation by hand')
                ->modalDescription('Use this when a new designation is published before an imported list carries it. Enter here also the people of the Lithuanian national list and of the terrorism list of the Financial Crime Investigation Service, because those lists are not published as files. Enter the companies of the transaction ban in Annex XIX of Council Regulation (EU) No 833/2014 here as well, with their subsidiaries that you know of. A hit on them refuses the money instead of freezing it. Every payment is screened against the entry at once, and every customer is checked against it within a minute.')
                ->form([
                    Select::make('source')->label('Where the designation was published')->options(array_map('ucfirst', SepaSanctionsDesignation::SOURCES))->default(SepaSanctionsDesignation::OFFICIAL_JOURNAL)->required()->native(false),
                    Radio::make('subject_type')->label('Who is listed')->options(SepaSanctionsDesignation::TYPES)->default(SepaSanctionsDesignation::PERSON)->required(),
                    Textarea::make('names')->label('The names, one on each line')->helperText('Enter the name and every alias the designation gives.')->required()->rows(4),
                    TextInput::make('birth_dates')->label('Birth dates')->helperText(ManualDesignations::BIRTH_DATE_HELP . ' Leave it empty when the designation gives none.')->maxLength(1000),
                    TextInput::make('reference')->label('The reference of the designation')->helperText('For example the Official Journal reference, the number of the government resolution, or the number of the order of the Financial Crime Investigation Service.')->required()->maxLength(300),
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
                        (string) ($data['source'] ?? SepaSanctionsDesignation::OFFICIAL_JOURNAL),
                    );
                    Notification::make()->title('The entry is in force. Every customer is checked against it within a minute.')->success()->send();
                })),
        ];
    }
}
