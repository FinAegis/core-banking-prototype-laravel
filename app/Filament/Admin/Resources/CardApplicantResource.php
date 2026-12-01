<?php

/**
 * CardApplicantResource: operator view of card applicants (cardholders).
 *
 * One row per cardholder with the identity-check status, the step the app
 * shows, the funding account, the deposit networks and the card, so support
 * can answer "why does this user's card setup not move" without SSH. The
 * detail page shows what Lepo answered last (approval flags and status fields
 * only, no personal data) and offers "Read status from Lepo", the same sync
 * the app's poll, the webhook and the scheduled sweep run.
 *
 * Read-only: no create, edit or delete. Card numbers and codes are never
 * stored here; questionnaire answers and the cardholder's own name and
 * address are not shown.
 */

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Providers\CardOnboardingSteps;
use App\Filament\Admin\Resources\CardApplicantResource\Pages;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Throwable;

class CardApplicantResource extends Resource
{
    use \App\Filament\Admin\Traits\RespectsModuleVisibility;

    protected static ?string $model = Cardholder::class;

    protected static ?string $navigationIcon = 'heroicon-o-credit-card';

    protected static ?string $navigationGroup = 'Banking';

    protected static ?string $navigationLabel = 'Card Applicants';

    protected static ?string $modelLabel = 'Card Applicant';

    protected static ?string $slug = 'card-applicants';

    protected static ?int $navigationSort = 30;

    /** Identity-check statuses a cardholder can have, in plain words. */
    private const KYC_STATUSES = [
        'pending'         => 'Not decided yet',
        'in_review'       => 'In review',
        'action_required' => 'Documents needed again',
        'verified'        => 'Verified',
        'rejected'        => 'Rejected',
    ];

    /** The steps the app shows (CardOnboardingSteps), in plain words. */
    private const STEPS = [
        'cardholder'          => 'Card form not filled in',
        'kyc'                 => 'Identity check not finished',
        'kyc_review'          => 'Identity check in review',
        'kyc_action_required' => 'User must send documents again',
        'kyc_rejected'        => 'Identity check rejected',
        'funding_pending'     => 'Waiting for the funding account',
        'ready'               => 'Ready for a card',
    ];

    public static function form(Form $form): Form
    {
        // Read-only resource: no form schema.
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user', 'fundingAccount.depositAddresses', 'cards']))
            ->columns([
                Tables\Columns\TextColumn::make('user.name')
                    ->label('User')
                    ->searchable(),
                Tables\Columns\TextColumn::make('provider')
                    ->label('Provider')
                    ->badge(),
                Tables\Columns\TextColumn::make('issuer_cardholder_id')
                    ->label('Provider User ID')
                    ->copyable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('kyc_status')
                    ->label('Identity Check')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::kycLabel($state))
                    ->color(fn (string $state): string => self::kycColor($state))
                    ->sortable(),
                Tables\Columns\TextColumn::make('app_step')
                    ->label('App Step')
                    ->getStateUsing(fn (Cardholder $record): string => CardOnboardingSteps::for($record))
                    ->formatStateUsing(fn (string $state): string => self::stepLabel($state))
                    ->badge()
                    ->color(fn (string $state): string => $state === 'ready' ? 'success' : ($state === 'kyc_rejected' ? 'danger' : 'warning')),
                Tables\Columns\TextColumn::make('fundingAccount.status')
                    ->label('Funding Account')
                    ->placeholder('None'),
                Tables\Columns\TextColumn::make('deposit_networks')
                    ->label('Deposit Networks')
                    ->getStateUsing(fn (Cardholder $record): int => self::depositNetworks($record)->count())
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('card')
                    ->label('Card')
                    ->getStateUsing(fn (Cardholder $record): ?string => self::cardSummary($record))
                    ->placeholder('No card'),
                Tables\Columns\TextColumn::make('verified_at')
                    ->label('Verified')
                    ->dateTime('Y-m-d H:i')
                    ->placeholder('Not yet')
                    ->sortable(),
                Tables\Columns\TextColumn::make('last_kyc_webhook_at')
                    ->label('Last Lepo Webhook')
                    ->getStateUsing(fn (Cardholder $record): ?string => self::dataTime($record, 'last_kyc_webhook_at'))
                    ->placeholder('None'),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('Y-m-d H:i')
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('provider')
                    ->options(['lepo' => 'Lepo', 'fincard' => 'FinCard']),
                SelectFilter::make('kyc_status')
                    ->label('Identity Check')
                    ->options(self::KYC_STATUSES),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
            ])
            ->bulkActions([])
            ->emptyStateHeading('No card applicants yet')
            ->emptyStateDescription('A row appears here when a user fills in the card form in the app.');
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Applicant')
                ->columns(3)
                ->schema([
                    Infolists\Components\TextEntry::make('user.name')->label('User'),
                    Infolists\Components\TextEntry::make('provider')->label('Provider')->badge(),
                    Infolists\Components\TextEntry::make('issuer_cardholder_id')->label('Provider User ID')->copyable()->placeholder('None'),
                    Infolists\Components\TextEntry::make('created_at')->label('Created')->dateTime('Y-m-d H:i'),
                ]),
            Infolists\Components\Section::make('Identity Check')
                ->columns(3)
                ->schema([
                    Infolists\Components\TextEntry::make('kyc_status')->label('Status')->badge()
                        ->formatStateUsing(fn (string $state): string => self::kycLabel($state))
                        ->color(fn (string $state): string => self::kycColor($state)),
                    Infolists\Components\TextEntry::make('app_step')->label('App Step')->badge()
                        ->state(fn (Cardholder $record): string => self::stepLabel(CardOnboardingSteps::for($record))),
                    Infolists\Components\TextEntry::make('verified_at')->label('Verified')->dateTime('Y-m-d H:i')->placeholder('Not yet'),
                    Infolists\Components\TextEntry::make('kyc_rejection_reason')->label('Reason From Lepo')->placeholder('None'),
                    Infolists\Components\TextEntry::make('kyc_started_at')->label('Identity-Check Link Handed Out')
                        ->state(fn (Cardholder $record): ?string => self::dataTime($record, 'kyc_started_at'))->placeholder('Never'),
                    Infolists\Components\TextEntry::make('last_kyc_webhook_at')->label('Last Lepo Webhook')
                        ->state(fn (Cardholder $record): ?string => self::lastWebhook($record))->placeholder('None'),
                ]),
            Infolists\Components\Section::make('Funding and Card')
                ->columns(3)
                ->schema([
                    Infolists\Components\TextEntry::make('fundingAccount.status')->label('Funding Account')->placeholder('None'),
                    Infolists\Components\TextEntry::make('deposit_networks')->label('Deposit Networks')
                        ->state(fn (Cardholder $record): string => self::depositNetworks($record)->implode(', '))->placeholder('None'),
                    Infolists\Components\TextEntry::make('card')->label('Card')
                        ->state(fn (Cardholder $record): ?string => self::cardSummary($record))->placeholder('No card'),
                ]),
            Infolists\Components\Section::make('Last Answer From Lepo')
                ->description('Approval flags and status fields only. Names, documents and dates of birth are never kept.')
                ->schema([
                    Infolists\Components\KeyValueEntry::make('lepo_kyc_status')
                        ->hiddenLabel()
                        ->keyLabel('Field')
                        ->valueLabel('Value')
                        ->state(fn (Cardholder $record): array => self::lepoAnswer($record))
                        ->placeholder('Lepo has not been read yet.'),
                ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCardApplicants::route('/'),
            'view'  => Pages\ViewCardApplicant::route('/{record}'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function kycLabel(string $status): string
    {
        return self::KYC_STATUSES[$status] ?? $status;
    }

    public static function stepLabel(string $step): string
    {
        return self::STEPS[$step] ?? $step;
    }

    private static function kycColor(string $status): string
    {
        return match ($status) {
            'verified'        => 'success',
            'rejected'        => 'danger',
            'action_required' => 'warning',
            'in_review'       => 'info',
            default           => 'gray',
        };
    }

    /**
     * Active deposit networks of the funding account, in the stored order.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    private static function depositNetworks(Cardholder $record): \Illuminate\Support\Collection
    {
        $account = $record->fundingAccount;
        if ($account === null) {
            return collect();
        }

        return $account->depositAddresses
            ->where('is_active', true)
            ->pluck('network')
            ->map(fn (mixed $network): string => (string) $network)
            ->unique()
            ->values();
    }

    /** "status · last4" of the newest card. */
    private static function cardSummary(Cardholder $record): ?string
    {
        /** @var Card|null $card */
        $card = $record->cards->sortByDesc('created_at')->first();

        return $card === null ? null : $card->status . ' · ' . $card->last4;
    }

    private static function dataTime(Cardholder $record, string $key): ?string
    {
        $data = is_array($record->verification_data) ? $record->verification_data : [];
        $value = $data[$key] ?? null;
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->utc()->format('Y-m-d H:i');
        } catch (Throwable) {
            return null;
        }
    }

    private static function lastWebhook(Cardholder $record): ?string
    {
        $time = self::dataTime($record, 'last_kyc_webhook_at');
        if ($time === null) {
            return null;
        }

        $data = is_array($record->verification_data) ? $record->verification_data : [];
        $type = $data['last_kyc_webhook_type'] ?? null;

        return is_string($type) && $type !== '' ? "{$time} ({$type})" : $time;
    }

    /**
     * The saved snapshot of Lepo's detailed status, flattened to
     * "section.field" keys with printable values.
     *
     * @return array<string, string>
     */
    private static function lepoAnswer(Cardholder $record): array
    {
        $data = is_array($record->verification_data) ? $record->verification_data : [];
        $snapshot = $data['lepo_kyc_status'] ?? null;
        if (! is_array($snapshot)) {
            return [];
        }

        $rows = [];
        foreach ($snapshot as $key => $value) {
            if (is_array($value)) {
                foreach ($value as $field => $item) {
                    $rows[$key . '.' . $field] = self::printable($item);
                }

                continue;
            }

            $rows[(string) $key] = self::printable($value);
        }

        return $rows;
    }

    private static function printable(mixed $value): string
    {
        return match (true) {
            $value === null   => 'null',
            is_bool($value)   => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default           => (string) json_encode($value),
        };
    }
}
