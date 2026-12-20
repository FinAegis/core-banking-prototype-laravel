<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaSanctionsDesignation;
use App\Domain\Sepa\Screening\ManualDesignations;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Filament\Admin\Resources\SepaSanctionsDesignationResource\Pages;
use App\Filament\Admin\Traits\RespectsModuleVisibility;
use App\Models\User;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * Sanctions designations entered by hand from the Official Journal (legal
 * review of 2026-12-18, point M6). Any administrator enters one; only a
 * compliance officer retires one. Hidden while SEPA is off.
 */
class SepaSanctionsDesignationResource extends Resource
{
    use RespectsModuleVisibility {
        shouldRegisterNavigation as moduleShowsNavigation;
    }

    protected static ?string $model = SepaSanctionsDesignation::class;

    protected static ?string $navigationIcon = 'heroicon-o-no-symbol';

    protected static ?string $navigationGroup = 'Banking';

    protected static ?string $navigationLabel = 'SEPA sanctions entered by hand';

    protected static ?string $modelLabel = 'sanctions designation entered by hand';

    protected static ?string $pluralModelLabel = 'sanctions designations entered by hand';

    protected static ?int $navigationSort = 44;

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

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('names')->label('Names')->wrap()
                    ->formatStateUsing(fn (SepaSanctionsDesignation $record): string => implode('; ', $record->names)),
                Tables\Columns\TextColumn::make('subject_type')->label('Kind')
                    ->formatStateUsing(fn (string $state): string => $state === SepaSanctionsDesignation::PERSON ? 'person' : 'company'),
                Tables\Columns\TextColumn::make('birth_dates')->label('Birth dates')->placeholder('—'),
                Tables\Columns\TextColumn::make('source')->label('Published in')->wrap()
                    ->formatStateUsing(fn (string $state): string => ucfirst(SepaSanctionsDesignation::SOURCES[$state] ?? $state)),
                Tables\Columns\TextColumn::make('reference')->label('Reference')->wrap()->limit(120),
                Tables\Columns\TextColumn::make('enterer.name')->label('Entered by')->placeholder('—'),
                Tables\Columns\TextColumn::make('created_at')->label('Entered')->since()->sortable()
                    ->tooltip(fn (SepaSanctionsDesignation $record): string => $record->created_at?->format('Y-m-d H:i') ?? ''),
                Tables\Columns\TextColumn::make('retired_at')->label('Retired')->placeholder('in force')
                    ->formatStateUsing(fn (SepaSanctionsDesignation $record): string => ($record->retired_at?->format('Y-m-d H:i') ?? '') . ($record->retire_note !== null ? '. ' . $record->retire_note : '')),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('No designation entered by hand is in force.')
            ->emptyStateDescription('Enter one when a new designation is published before an imported list carries it. Enter here also the people of the Lithuanian national list and of the terrorism list of the Financial Crime Investigation Service.')
            ->filters([
                SelectFilter::make('state')
                    ->label('State')
                    ->options(['active' => 'in force', 'retired' => 'retired'])
                    ->default('active')
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        'active'  => $query->whereNull('retired_at'),
                        'retired' => $query->whereNotNull('retired_at'),
                        default   => $query,
                    }),
            ])
            ->actions([
                Action::make('retire')
                    ->label('Retire')
                    ->icon('heroicon-o-archive-box')
                    ->color('danger')
                    ->visible(fn (SepaSanctionsDesignation $record): bool => $record->retired_at === null
                        && Auth::user() instanceof User
                        && SepaApprovals::canApprove(Auth::user()))
                    ->modalHeading('Retire this entry')
                    ->modalDescription(fn (SepaSanctionsDesignation $record): string => self::retireText($record))
                    ->form([
                        Textarea::make('note')->label('Why the entry is retired')->required()->maxLength(2000),
                    ])
                    ->action(fn (SepaSanctionsDesignation $record, array $data) => self::attempt(function () use ($record, $data): void {
                        app(ManualDesignations::class)->retire($record, SepaPaymentResource::operator(), (string) $data['note']);
                        Notification::make()->title('The entry is retired.')->success()->send();
                    })),
            ]);
    }

    /**
     * What retiring does, with the customers who stay held.
     */
    public static function retireText(SepaSanctionsDesignation $record): string
    {
        $text = 'Screening stops checking this entry. ' . match ($record->source) {
            SepaSanctionsDesignation::OFFICIAL_JOURNAL => 'Retire it once the European Union list carries the designation, or when it was entered by mistake.',
            SepaSanctionsDesignation::OTHER_LIST       => 'Retire it when the person is taken off that list, or when it was entered by mistake.',
            SepaSanctionsDesignation::ANNEX_XIX        => 'Retire it when the entity is taken off Annex XIX, or when it was entered by mistake.',
            default                                    => 'Retire it when the person is taken off the ' . (SepaSanctionsDesignation::SOURCES[$record->source] ?? 'list') . ', or when it was entered by mistake.',
        };
        $held = ManualDesignations::customersWithHit($record);
        if ($held === 0) {
            return $text . ' No customer has a hit on this entry.';
        }

        return $text . ' ' . ($held === 1 ? '1 customer has a hit on this entry.' : "{$held} customers have a hit on this entry.")
            . ' Each of them stays held until an operator decides the case. If an imported list carries the same person, the next check opens a case for that list entry too.';
    }

    public static function attempt(callable $action): void
    {
        try {
            $action();
        } catch (SepaOperatorRefused $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSepaSanctionsDesignations::route('/'),
        ];
    }
}
