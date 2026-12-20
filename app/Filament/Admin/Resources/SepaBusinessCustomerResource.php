<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Domain\Sepa\Models\SepaBusinessPerson;
use App\Domain\Sepa\Models\SepaBusinessProfile;
use App\Domain\Sepa\Screening\SanctionsBirthDates;
use App\Domain\Sepa\Services\SepaBusinessCustomers;
use App\Filament\Admin\Resources\SepaBusinessCustomerResource\Pages;
use App\Filament\Admin\Traits\RespectsModuleVisibility;
use App\Models\Team;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The business customers of SEPA: the company details and the beneficial
 * owners, managers and representatives that screening checks with the
 * owner (legal review of 2026-12-18, point M5). An operator enters them
 * from the company register and the documents the business gives, then
 * marks them checked; SEPA stays closed to the business until then. Hidden
 * while SEPA is off.
 */
class SepaBusinessCustomerResource extends Resource
{
    use RespectsModuleVisibility {
        shouldRegisterNavigation as moduleShowsNavigation;
    }

    protected static ?string $model = Team::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-office';

    protected static ?string $navigationGroup = 'Banking';

    protected static ?string $navigationLabel = 'SEPA business customers';

    protected static ?string $modelLabel = 'SEPA business customer';

    protected static ?string $pluralModelLabel = 'SEPA business customers';

    protected static ?int $navigationSort = 45;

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
     * @return Builder<Team>
     */
    public static function getEloquentQuery(): Builder
    {
        return Team::query()->where('is_business_organization', true)->with('owner');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Team')->searchable(),
                Tables\Columns\TextColumn::make('owner.name')->label('Owner')->placeholder('—'),
                Tables\Columns\TextColumn::make('legal_name')->label('Legal name')->wrap()->placeholder('not entered')
                    ->state(fn (Team $record): ?string => SepaBusinessCustomers::profile($record)?->legal_name),
                Tables\Columns\TextColumn::make('registration_number')->label('Registration number')->placeholder('—')
                    ->state(fn (Team $record): ?string => SepaBusinessCustomers::profile($record)?->registration_number),
                Tables\Columns\TextColumn::make('persons')->label('Persons screened')->wrap()->placeholder('none')
                    ->state(fn (Team $record): ?string => self::personsText($record)),
                Tables\Columns\TextColumn::make('checked')->label('Checked')->placeholder('not checked')
                    ->state(fn (Team $record): ?string => SepaBusinessCustomers::profile($record)?->checked_at?->format('Y-m-d H:i')),
                Tables\Columns\TextColumn::make('ready')->label('SEPA')->badge()
                    ->state(fn (Team $record): string => SepaBusinessCustomers::ready($record) ? 'open' : 'closed')
                    ->color(fn (string $state): string => $state === 'open' ? 'success' : 'warning'),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('No business customer is registered.')
            ->emptyStateDescription('A business customer appears here once it signs up as a business.')
            ->filters([
                SelectFilter::make('state')
                    ->label('State')
                    ->options(['waiting' => 'not checked yet', 'checked' => 'checked'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'waiting' => $query->whereNotIn('id', SepaBusinessProfile::query()->whereNotNull('checked_at')->select('team_id')),
                        'checked' => $query->whereIn('id', SepaBusinessProfile::query()->whereNotNull('checked_at')->select('team_id')),
                        default   => $query,
                    }),
            ])
            ->actions([
                Action::make('details')
                    ->label('Company details')
                    ->icon('heroicon-o-pencil-square')
                    ->modalHeading('Company details')
                    ->modalDescription('Copy the details from the company register. Screening checks the legal name together with the owner of this team.')
                    ->fillForm(fn (Team $record): array => [
                        'legal_name'          => SepaBusinessCustomers::profile($record)?->legal_name,
                        'registration_number' => SepaBusinessCustomers::profile($record)?->registration_number,
                        'country'             => SepaBusinessCustomers::profile($record)?->country,
                    ])
                    ->form([
                        TextInput::make('legal_name')->label('Legal name')->helperText('Write it as the company register does, with the legal form.')->required()->maxLength(300),
                        TextInput::make('registration_number')->label('Registration number')->maxLength(60),
                        TextInput::make('country')->label('Country of registration')->helperText('Enter the two-letter country code, such as LT. The business cannot be marked as checked without it.')->required()->maxLength(60),
                    ])
                    ->action(fn (Team $record, array $data) => SepaSanctionsDesignationResource::attempt(function () use ($record, $data): void {
                        app(SepaBusinessCustomers::class)->saveDetails(SepaPaymentResource::operator(), $record, (string) $data['legal_name'], self::text($data['registration_number'] ?? null), self::text($data['country'] ?? null));
                        Notification::make()->title('The company details are saved. The owner was screened again. Mark the details as checked again after you compare them with the documents.')->success()->send();
                    })),
                Action::make('add_person')
                    ->label('Add a person')
                    ->icon('heroicon-o-user-plus')
                    ->visible(fn (Team $record): bool => SepaBusinessCustomers::profile($record) instanceof SepaBusinessProfile)
                    ->modalHeading('Add a beneficial owner, manager or representative')
                    ->modalDescription('Enter every person who owns or controls more than a quarter of the company. Enter its managers and every person who acts for it too. Take the names and birth dates from the documents.')
                    ->form([
                        Select::make('role')->label('Role')->options(SepaBusinessPerson::ROLES)->required()->native(false),
                        TextInput::make('name')->label('Full name')->required()->maxLength(300),
                        DatePicker::make('birth_date')->label('Birth date')->native(false)->maxDate(now()),
                        TextInput::make('ownership_percent')->label('Share of ownership in percent')->helperText('Leave it empty for a person who owns no share.')->maxLength(10),
                        TextInput::make('country')->label('Country of residence')->helperText('Enter the two-letter country code, such as LT.')->maxLength(60),
                    ])
                    ->action(fn (Team $record, array $data) => SepaSanctionsDesignationResource::attempt(function () use ($record, $data): void {
                        app(SepaBusinessCustomers::class)->addPerson(
                            SepaPaymentResource::operator(),
                            $record,
                            (string) $data['role'],
                            (string) $data['name'],
                            self::text($data['birth_date'] ?? null),
                            self::text($data['ownership_percent'] ?? null),
                            self::text($data['country'] ?? null),
                        );
                        Notification::make()->title('The person is added. The owner was screened again. Mark the details as checked again after you compare them with the documents.')->success()->send();
                    })),
                Action::make('remove_person')
                    ->label('Remove a person')
                    ->icon('heroicon-o-user-minus')
                    ->color('danger')
                    ->visible(fn (Team $record): bool => self::personOptions($record) !== [])
                    ->modalHeading('Remove a person')
                    ->modalDescription('Remove a person who no longer owns, manages or represents the company. The record of the person stays.')
                    ->form(fn (Team $record): array => [
                        Select::make('person')->label('Person')->options(self::personOptions($record))->required()->native(false),
                    ])
                    ->action(fn (Team $record, array $data) => SepaSanctionsDesignationResource::attempt(function () use ($record, $data): void {
                        $profile = SepaBusinessCustomers::profile($record);
                        $person = $profile?->persons()->where('uuid', (string) $data['person'])->first();
                        if ($person instanceof SepaBusinessPerson) {
                            app(SepaBusinessCustomers::class)->removePerson(SepaPaymentResource::operator(), $person);
                            Notification::make()->title('The person is removed. The owner was screened again. Mark the details as checked again after you compare them with the documents.')->success()->send();
                        }
                    })),
                Action::make('checked')
                    ->label('Mark as checked')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (Team $record): bool => SepaBusinessCustomers::profile($record) instanceof SepaBusinessProfile)
                    ->requiresConfirmation()
                    ->modalHeading('Mark the details as checked')
                    ->modalDescription('Confirm that you compared the details with the company register and the documents of the business. SEPA opens for the business once a beneficial owner or a manager is entered. Every later change to the details needs a new check.')
                    ->action(fn (Team $record) => SepaSanctionsDesignationResource::attempt(function () use ($record): void {
                        app(SepaBusinessCustomers::class)->markChecked(SepaPaymentResource::operator(), $record);
                        Notification::make()->title(SepaBusinessCustomers::ready($record)
                            ? 'The details are marked as checked. SEPA is open for this business.'
                            : 'The details are marked as checked. SEPA stays closed until a beneficial owner or a manager is entered.')->success()->send();
                    })),
            ]);
    }

    /** The persons in force, in one line each. */
    public static function personsText(Team $team): ?string
    {
        $profile = SepaBusinessCustomers::profile($team);
        if (! $profile instanceof SepaBusinessProfile) {
            return null;
        }
        $lines = SepaBusinessCustomers::personsInForce($profile)->map(fn (SepaBusinessPerson $person): string => $person->name . ', ' . (SepaBusinessPerson::ROLES[$person->role] ?? $person->role)
            . ($person->birth_date !== null ? ', born on ' . SanctionsBirthDates::describe($person->birth_date) : '')
            . ($person->shareInWords() !== null ? ', with ' . $person->shareInWords() : ''))->all();

        return $lines === [] ? null : implode('; ', $lines);
    }

    /**
     * @return array<string, string>
     */
    public static function personOptions(Team $team): array
    {
        $profile = SepaBusinessCustomers::profile($team);
        if (! $profile instanceof SepaBusinessProfile) {
            return [];
        }

        return SepaBusinessCustomers::personsInForce($profile)
            ->mapWithKeys(fn (SepaBusinessPerson $person): array => [$person->uuid => $person->name . ', ' . (SepaBusinessPerson::ROLES[$person->role] ?? $person->role)])
            ->all();
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSepaBusinessCustomers::route('/'),
        ];
    }
}
