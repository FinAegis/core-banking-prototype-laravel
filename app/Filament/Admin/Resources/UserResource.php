<?php

namespace App\Filament\Admin\Resources;

use App\Domain\AccountProvisioning\Enums\GrantedFeature;
use App\Domain\AccountProvisioning\Models\FeatureGrant;
use App\Domain\AccountProvisioning\Services\FeatureGrants;
use App\Domain\CardIssuance\Providers\CardProviderSelector;
use App\Domain\Subscription\Services\ProGifts;
use App\Filament\Admin\Resources\UserResource\Pages;
use App\Models\User;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class UserResource extends Resource
{
    use \App\Filament\Admin\Traits\RespectsModuleVisibility;

    protected static ?string $model = User::class;

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationGroup = 'System';

    protected static ?int $navigationSort = 10;

    public static function form(Form $form): Form
    {
        return $form
            ->schema(
                [
                    Forms\Components\TextInput::make('uuid')
                        ->label('UUID')
                        ->required(),
                    Forms\Components\TextInput::make('name')
                        ->required()
                        ->maxLength(255),
                    Forms\Components\TextInput::make('email')
                        ->email()
                        ->required()
                        ->maxLength(255),
                    Forms\Components\DateTimePicker::make('email_verified_at'),
                    Forms\Components\TextInput::make('password')
                        ->password()
                        ->required()
                        ->maxLength(255),
                    Forms\Components\Textarea::make('two_factor_secret')
                        ->columnSpanFull(),
                    Forms\Components\Textarea::make('two_factor_recovery_codes')
                        ->columnSpanFull(),
                    Forms\Components\DateTimePicker::make('two_factor_confirmed_at'),
                    Forms\Components\TextInput::make('current_team_id')
                        ->numeric()
                        ->default(null),
                    Forms\Components\TextInput::make('profile_photo_path')
                        ->maxLength(2048)
                        ->default(null),
                    Forms\Components\TextInput::make('stripe_id')
                        ->maxLength(255)
                        ->default(null),
                    Forms\Components\TextInput::make('pm_type')
                        ->maxLength(255)
                        ->default(null),
                    Forms\Components\TextInput::make('pm_last_four')
                        ->maxLength(4)
                        ->default(null),
                    Forms\Components\DateTimePicker::make('trial_ends_at'),
                ]
            );
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(
                fn (Builder $query): Builder => $query->withExists([
                    'featureGrants as card_pilot' => self::onlyCardGrants(...),
                ])
            )
            ->columns(
                [
                    Tables\Columns\TextColumn::make('uuid')
                        ->label('UUID'),
                    Tables\Columns\TextColumn::make('name')
                        ->searchable(),
                    Tables\Columns\TextColumn::make('email')
                        ->searchable(),
                    Tables\Columns\IconColumn::make('card_pilot')
                        ->label('Card pilot')
                        ->boolean()
                        ->tooltip('Yes when cards were switched on here or with cards:pilot. Users named only in the server setting show as no.')
                        ->visible(fn (): bool => self::cardsOffered()),
                    Tables\Columns\TextColumn::make('email_verified_at')
                        ->dateTime()
                        ->sortable(),
                    Tables\Columns\TextColumn::make('two_factor_confirmed_at')
                        ->dateTime()
                        ->sortable(),
                    Tables\Columns\TextColumn::make('current_team_id')
                        ->numeric()
                        ->sortable(),
                    Tables\Columns\TextColumn::make('profile_photo_path')
                        ->searchable(),
                    Tables\Columns\TextColumn::make('created_at')
                        ->dateTime()
                        ->sortable()
                        ->toggleable(isToggledHiddenByDefault: true),
                    Tables\Columns\TextColumn::make('updated_at')
                        ->dateTime()
                        ->sortable()
                        ->toggleable(isToggledHiddenByDefault: true),
                    Tables\Columns\TextColumn::make('stripe_id')
                        ->searchable(),
                    Tables\Columns\TextColumn::make('pm_type')
                        ->searchable(),
                    Tables\Columns\TextColumn::make('pm_last_four')
                        ->searchable(),
                    Tables\Columns\TextColumn::make('trial_ends_at')
                        ->dateTime()
                        ->sortable(),
                ]
            )
            ->filters(
                [
                    Tables\Filters\Filter::make('card_pilot')
                        ->label('In the card pilot')
                        ->query(self::onlyUsersWithCards(...))
                        ->visible(fn (): bool => self::cardsOffered()),
                ]
            )
            ->actions(
                [
                    Tables\Actions\EditAction::make(),
                    self::enableCardsAction(),
                    self::disableCardsAction(),
                    self::showEarlyPricesAction(),
                    self::hideEarlyPricesAction(),
                    self::giveProGiftAction(),
                    self::endProGiftAction(),
                ]
            )
            ->bulkActions(
                [
                    Tables\Actions\BulkActionGroup::make(
                        [
                            Tables\Actions\DeleteBulkAction::make(),
                        ]
                    ),
                ]
            );
    }

    /**
     * Puts the user in the card pilot (user_feature_grants), with an audit row.
     */
    private static function enableCardsAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('enableCards')
            ->label('Enable cards')
            ->icon('heroicon-o-credit-card')
            ->color('success')
            ->visible(fn (User $record): bool => self::cardsOffered() && ! self::hasCards($record))
            ->modalHeading(fn (User $record): string => "Enable cards for {$record->email}?")
            ->modalDescription('The user can then apply for a card and top it up in the app.')
            ->form([
                Forms\Components\TextInput::make('note')
                    ->label('Why (optional)')
                    ->maxLength(255),
            ])
            ->action(function (User $record, array $data): void {
                $operator = auth()->user();
                if (! $operator instanceof User) {
                    return;
                }

                $note = isset($data['note']) && is_string($data['note']) ? $data['note'] : null;
                $added = app(FeatureGrants::class)->grant($record, GrantedFeature::Cards, $operator, $note, 'admin');

                Notification::make()
                    ->title($added ? "Cards are on for {$record->email}." : "{$record->email} already has cards.")
                    ->success()
                    ->send();
            });
    }

    /**
     * Takes the user out of the card pilot. A card already issued keeps working.
     */
    private static function disableCardsAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('disableCards')
            ->label('Disable cards')
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->visible(fn (User $record): bool => self::cardsOffered() && self::hasCards($record))
            ->requiresConfirmation()
            ->modalHeading(fn (User $record): string => "Disable cards for {$record->email}?")
            ->modalDescription('The user can no longer apply for a card, top it up or withdraw from it. A card already issued is not closed.')
            ->action(function (User $record): void {
                $operator = auth()->user();
                if (! $operator instanceof User) {
                    return;
                }

                app(FeatureGrants::class)->revoke($record, GrantedFeature::Cards, $operator, 'admin');

                if (CardProviderSelector::onLepoPilotSetting($record)) {
                    Notification::make()
                        ->title("Cards stay on for {$record->email}.")
                        ->body('The server setting CARD_PROVIDER_LEPO_PILOT_USERS still lists this user. Remove the user there too.')
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()->title("Cards are off for {$record->email}.")->success()->send();
            });
    }

    /**
     * Shows Zelta's prices to one user before the start date: the top-up fee
     * applies and the app offers Zelta Pro.
     */
    private static function showEarlyPricesAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('showEarlyPrices')
            ->label('Show prices early')
            ->icon('heroicon-o-tag')
            ->color('warning')
            ->visible(fn (User $record): bool => ! app(FeatureGrants::class)->has($record, GrantedFeature::EarlyPrices))
            ->modalHeading(fn (User $record): string => "Show the prices early to {$record->email}?")
            ->modalDescription('The user then pays Zelta\'s top-up fee and sees Zelta Pro in the app before the start date. Use it only for the team and with their consent.')
            ->form([
                Forms\Components\TextInput::make('note')
                    ->label('Why (optional)')
                    ->maxLength(255),
            ])
            ->action(function (User $record, array $data): void {
                $operator = auth()->user();
                if (! $operator instanceof User) {
                    return;
                }

                $note = isset($data['note']) && is_string($data['note']) ? $data['note'] : null;
                $added = app(FeatureGrants::class)->grant($record, GrantedFeature::EarlyPrices, $operator, $note, 'admin');

                Notification::make()
                    ->title($added ? "Early prices are on for {$record->email}." : "{$record->email} already has early prices.")
                    ->success()
                    ->send();
            });
    }

    private static function hideEarlyPricesAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('hideEarlyPrices')
            ->label('Hide prices early')
            ->icon('heroicon-o-no-symbol')
            ->color('gray')
            ->visible(fn (User $record): bool => app(FeatureGrants::class)->has($record, GrantedFeature::EarlyPrices))
            ->requiresConfirmation()
            ->modalHeading(fn (User $record): string => "Stop showing the prices early to {$record->email}?")
            ->modalDescription('The user is then treated like everyone else: no Zelta top-up fee and no Zelta Pro offer until the start date.')
            ->action(function (User $record): void {
                $operator = auth()->user();
                if (! $operator instanceof User) {
                    return;
                }

                app(FeatureGrants::class)->revoke($record, GrantedFeature::EarlyPrices, $operator, 'admin');

                Notification::make()->title("Early prices are off for {$record->email}.")->success()->send();
            });
    }

    /**
     * Gives Zelta Pro without a store purchase, for a number of months.
     */
    private static function giveProGiftAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('giveProGift')
            ->label('Give Pro gift')
            ->icon('heroicon-o-gift')
            ->color('success')
            ->visible(fn (User $record): bool => app(ProGifts::class)->active($record) === null)
            ->modalHeading(fn (User $record): string => "Give Zelta Pro to {$record->email}?")
            ->modalDescription('The user gets Zelta Pro for free until the end date. A store purchase still works and replaces the gift.')
            ->form([
                Forms\Components\TextInput::make('months')
                    ->label('Months')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(ProGifts::MAX_MONTHS)
                    ->default(3)
                    ->required(),
                Forms\Components\TextInput::make('note')
                    ->label('Why (optional)')
                    ->maxLength(255),
            ])
            ->action(function (User $record, array $data): void {
                $operator = auth()->user();
                if (! $operator instanceof User) {
                    return;
                }

                $note = isset($data['note']) && is_string($data['note']) ? $data['note'] : null;
                $gift = app(ProGifts::class)->give($record, (int) $data['months'], $operator, $note, 'admin');

                Notification::make()
                    ->title($gift !== null
                        ? "{$record->email} has Zelta Pro until {$gift->ends_at->toDateString()}."
                        : "{$record->email} already has a Pro gift.")
                    ->success()
                    ->send();
            });
    }

    private static function endProGiftAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('endProGift')
            ->label('End Pro gift')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->visible(fn (User $record): bool => app(ProGifts::class)->active($record) !== null)
            ->requiresConfirmation()
            ->modalHeading(fn (User $record): string => "End the Pro gift of {$record->email}?")
            ->modalDescription('The user goes back to the free plan now, unless they also bought Pro in the store.')
            ->action(function (User $record): void {
                $operator = auth()->user();
                if (! $operator instanceof User) {
                    return;
                }

                app(ProGifts::class)->revoke($record, $operator, 'admin');

                Notification::make()->title("The Pro gift of {$record->email} has ended.")->success()->send();
            });
    }

    /**
     * Uses the card_pilot flag the table query loads; asks the database when
     * the record came from elsewhere.
     */
    private static function hasCards(User $record): bool
    {
        if (array_key_exists('card_pilot', $record->getAttributes())) {
            return (bool) $record->getAttribute('card_pilot');
        }

        return app(FeatureGrants::class)->has($record, GrantedFeature::Cards);
    }

    /**
     * Filament fills filter arguments by name, so the parameter must be $query.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    private static function onlyUsersWithCards(Builder $query): Builder
    {
        return $query->whereHas('featureGrants', self::onlyCardGrants(...));
    }

    /**
     * @param  Builder<FeatureGrant>  $grants
     * @return Builder<FeatureGrant>
     */
    private static function onlyCardGrants(Builder $grants): Builder
    {
        return $grants->where('feature', GrantedFeature::Cards->value);
    }

    /**
     * The card switches show only where Lepo cards are on.
     */
    private static function cardsOffered(): bool
    {
        return in_array('lepo', CardProviderSelector::listFromConfig('cardissuance.providers.enabled'), true);
    }

    public static function getRelations(): array
    {
        return [
            UserResource\RelationManagers\BlockchainAddressesRelationManager::class,
            UserResource\RelationManagers\BlockchainTransactionsRelationManager::class,
            UserResource\RelationManagers\WalletSendRecordsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit'   => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}
