<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaResidenceDeclaration;
use App\Domain\Sepa\Services\RussiaMeasures;
use App\Filament\Admin\Resources\SepaResidenceDeclarationResource\Pages;
use App\Filament\Admin\Traits\RespectsModuleVisibility;
use App\Models\User;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where SEPA customers live, and the exemptions from the Russia rules
 * (Council Regulation (EU) No 833/2014, Article 5b; RussiaMeasures). Only a
 * compliance officer changes a country or an exemption. Hidden while SEPA is
 * off.
 */
class SepaResidenceDeclarationResource extends Resource
{
    use RespectsModuleVisibility {
        shouldRegisterNavigation as moduleShowsNavigation;
    }

    protected static ?string $model = SepaResidenceDeclaration::class;

    protected static ?string $navigationIcon = 'heroicon-o-globe-europe-africa';

    protected static ?string $navigationGroup = 'Banking';

    protected static ?string $navigationLabel = 'SEPA residence';

    protected static ?string $modelLabel = 'SEPA residence';

    protected static ?string $pluralModelLabel = 'SEPA residence';

    protected static ?int $navigationSort = 46;

    public static function canAccess(): bool
    {
        return (bool) config('sepa.enabled', false) && parent::canAccess();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess() && static::moduleShowsNavigation();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * @return Builder<SepaResidenceDeclaration>
     */
    public static function getEloquentQuery(): Builder
    {
        return SepaResidenceDeclaration::query()->with(['user', 'recorder']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('user.name')->label('Customer')->placeholder('deleted account')->searchable(),
                Tables\Columns\TextColumn::make('user.email')->label('Email address')->placeholder('—')->searchable(),
                Tables\Columns\TextColumn::make('residence_country')->label('Lives in')->searchable(),
                Tables\Columns\TextColumn::make('declared_at')->label('Stated')->dateTime('Y-m-d H:i'),
                Tables\Columns\TextColumn::make('exemption')->label('Exemption')->placeholder('none')->wrap()
                    ->formatStateUsing(fn (SepaResidenceDeclaration $record): string => self::exemptionText($record)),
                Tables\Columns\TextColumn::make('recorder.name')->label('Recorded by')->placeholder('—'),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('No customer has stated where they live yet.')
            ->emptyStateDescription('A customer states the country where they live before their SEPA account opens.')
            ->actions([
                Action::make('exemption')
                    ->label('Record an exemption')
                    ->icon('heroicon-o-identification')
                    ->modalHeading('Record an exemption from the Russia rules')
                    ->modalDescription('Record it only after you have seen the document. Citizens of the European Union, the European Economic Area and Switzerland are exempt. People with a residence permit in one of those countries are exempt until the permit ends. A business registered in Russia stays closed whatever the exemption.')
                    ->form([
                        Select::make('kind')->label('What the document shows')->options(RussiaMeasures::EXEMPTIONS)->required()->native(false),
                        TextInput::make('country')->label('Country of the citizenship or the permit')->helperText('Enter the two-letter country code, such as LT.')->required()->maxLength(2),
                        DatePicker::make('until')->label('Last day the permit is valid')->helperText('Leave it empty for a citizenship.')->native(false)->displayFormat('Y-m-d')->format('Y-m-d'),
                        Textarea::make('note')->label('Which document you checked')->required()->maxLength(2000),
                    ])
                    ->action(fn (SepaResidenceDeclaration $record, array $data) => SepaSanctionsDesignationResource::attempt(function () use ($record, $data): void {
                        app(RussiaMeasures::class)->recordExemption(SepaPaymentResource::operator(), self::customer($record), (string) $data['kind'], (string) $data['country'], isset($data['until']) ? (string) $data['until'] : null, (string) $data['note']);
                        Notification::make()->title('The exemption is recorded.')->success()->send();
                    })),
                Action::make('remove_exemption')
                    ->label('Remove the exemption')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (SepaResidenceDeclaration $record): bool => $record->exemption !== null)
                    ->form([
                        Textarea::make('note')->label('Why the exemption is removed')->required()->maxLength(2000),
                    ])
                    ->action(fn (SepaResidenceDeclaration $record, array $data) => SepaSanctionsDesignationResource::attempt(function () use ($record, $data): void {
                        app(RussiaMeasures::class)->removeExemption(SepaPaymentResource::operator(), self::customer($record), (string) $data['note']);
                        Notification::make()->title('The exemption is removed.')->success()->send();
                    })),
                Action::make('country')
                    ->label('Change the country')
                    ->icon('heroicon-o-pencil-square')
                    ->modalDescription('Change it only with proof that the customer lives somewhere else.')
                    ->fillForm(fn (SepaResidenceDeclaration $record): array => ['country' => $record->residence_country])
                    ->form([
                        TextInput::make('country')->label('Country where the customer lives')->helperText('Enter the two-letter country code, such as LT.')->required()->maxLength(2),
                        Textarea::make('note')->label('Why it changes')->required()->maxLength(2000),
                    ])
                    ->action(fn (SepaResidenceDeclaration $record, array $data) => SepaSanctionsDesignationResource::attempt(function () use ($record, $data): void {
                        app(RussiaMeasures::class)->changeCountry(SepaPaymentResource::operator(), self::customer($record), (string) $data['country'], (string) $data['note']);
                        Notification::make()->title('The country is changed.')->success()->send();
                    })),
            ]);
    }

    public static function exemptionText(SepaResidenceDeclaration $record): string
    {
        if ($record->exemption === null) {
            return 'none';
        }
        $text = ($record->exemption === RussiaMeasures::CITIZENSHIP ? 'Citizenship of ' : 'Residence permit of ') . $record->exemption_country;
        if ($record->exemption_until !== null) {
            $text .= ', valid until ' . $record->exemption_until->toDateString();
        }

        return RussiaMeasures::exempt($record) ? $text : $text . ', expired';
    }

    private static function customer(SepaResidenceDeclaration $record): User
    {
        $user = User::query()->find($record->user_id);
        if (! $user instanceof User) {
            throw new SepaOperatorRefused('The account of this customer was deleted.');
        }

        return $user;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSepaResidenceDeclarations::route('/'),
        ];
    }
}
