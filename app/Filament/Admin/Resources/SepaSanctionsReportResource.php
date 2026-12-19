<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Domain\Sepa\Services\LithuanianCalendar;
use App\Domain\Sepa\Services\SanctionsReportPack;
use App\Domain\Sepa\Services\SanctionsReports;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Filament\Admin\Resources\SepaSanctionsReportResource\Pages;
use App\Filament\Admin\Traits\RespectsModuleVisibility;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Report tasks for sanctions holds (legal review of 2026-12-18, point M4).
 * The compliance officer records here when the report was sent and the
 * authority's reference, closes a task that needs no report, and downloads
 * the evidence pack. Hidden while SEPA is off.
 */
class SepaSanctionsReportResource extends Resource
{
    use RespectsModuleVisibility {
        shouldRegisterNavigation as moduleShowsNavigation;
    }

    protected static ?string $model = SepaSanctionsReport::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Banking';

    protected static ?string $navigationLabel = 'SEPA sanctions reports';

    protected static ?string $modelLabel = 'sanctions report task';

    protected static ?int $navigationSort = 43;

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

    public static function getNavigationBadge(): ?string
    {
        $open = SepaSanctionsReport::query()->where('status', SepaSanctionsReport::OPEN)->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        $officer = fn (): bool => ($user = Auth::user()) instanceof User && SepaApprovals::canApprove($user);

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('kind')->label('What')->badge()
                    ->formatStateUsing(fn (string $state): string => SepaSanctionsReport::KINDS[$state] ?? $state),
                Tables\Columns\TextColumn::make('customer.name')->label('Customer')->placeholder('—'),
                Tables\Columns\TextColumn::make('payment.uuid')->label('Payment')->placeholder('—')->limit(8)
                    ->url(fn (SepaSanctionsReport $record): ?string => $record->payment instanceof SepaPayment
                        ? SepaPaymentResource::getUrl('view', ['record' => $record->payment])
                        : null),
                Tables\Columns\TextColumn::make('started_at')->label('Hold started')->dateTime('Y-m-d H:i', 'Europe/Vilnius')->sortable(),
                Tables\Columns\TextColumn::make('due_at')->label('Due')->dateTime('Y-m-d H:i', 'Europe/Vilnius')->sortable()
                    ->color(fn (SepaSanctionsReport $record): ?string => $record->status !== SepaSanctionsReport::OPEN ? null : match (true) {
                        $record->overdue_at !== null   => 'danger',
                        $record->escalated_at !== null => 'warning',
                        default                        => null,
                    })
                    ->description(fn (SepaSanctionsReport $record): ?string => $record->status === SepaSanctionsReport::OPEN && $record->due_at->isPast() ? 'overdue' : null),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state): string => SepaSanctionsReport::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => $state === SepaSanctionsReport::OPEN ? 'warning' : 'success'),
                Tables\Columns\TextColumn::make('authority_reference')->label('Authority reference')->placeholder('—'),
                Tables\Columns\TextColumn::make('notes')->label('Notes')->wrap()->limit(160)->placeholder('—')
                    ->tooltip(fn (SepaSanctionsReport $record): ?string => $record->notes),
            ])
            ->defaultSort('due_at')
            ->filters([
                SelectFilter::make('status')
                    ->options(SepaSanctionsReport::STATUSES)
                    ->default(SepaSanctionsReport::OPEN),
            ])
            ->actions([
                Action::make('record')
                    ->label(fn (SepaSanctionsReport $record): string => $record->status === SepaSanctionsReport::REPORTED ? 'Correct the report' : 'Record the report')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('success')
                    ->visible($officer)
                    ->modalDescription('Record this after the report was sent to the Financial Crime Investigation Service.')
                    ->fillForm(fn (SepaSanctionsReport $record): array => [
                        'authority_reference'  => $record->authority_reference,
                        'aml_report_reference' => $record->aml_report_reference,
                        'reported_at'          => CarbonImmutable::instance($record->reported_at ?? now())->setTimezone(LithuanianCalendar::ZONE)->format('Y-m-d H:i:s'),
                    ])
                    ->form([
                        TextInput::make('authority_reference')->label('The reference number the authority gave')->required()->maxLength(100),
                        DateTimePicker::make('reported_at')->label('When the report was sent, in Vilnius time')->seconds(false)->required(),
                        TextInput::make('aml_report_reference')->label('The reference of the anti-money-laundering report, if there is one')->maxLength(100),
                    ])
                    ->action(fn (SepaSanctionsReport $record, array $data) => self::attempt(function () use ($record, $data): void {
                        app(SanctionsReports::class)->record(
                            $record,
                            SepaPaymentResource::operator(),
                            (string) $data['authority_reference'],
                            (string) ($data['aml_report_reference'] ?? ''),
                            CarbonImmutable::parse((string) $data['reported_at'], LithuanianCalendar::ZONE),
                        );
                        Notification::make()->title('The report is recorded.')->success()->send();
                    })),
                Action::make('close')
                    ->label('Close without a report')
                    ->icon('heroicon-o-x-mark')
                    ->color('gray')
                    ->visible(fn (SepaSanctionsReport $record): bool => $record->status === SepaSanctionsReport::OPEN && $officer())
                    ->modalDescription('Close the task only when no report is needed, for example when the check found no match. The reason stays on the task.')
                    ->form([
                        Textarea::make('note')->label('Why no report is needed')->required()->maxLength(2000),
                    ])
                    ->action(fn (SepaSanctionsReport $record, array $data) => self::attempt(function () use ($record, $data): void {
                        app(SanctionsReports::class)->close($record, SepaPaymentResource::operator(), (string) $data['note']);
                        Notification::make()->title('The task is closed without a report.')->success()->send();
                    })),
                Action::make('pack')
                    ->label('Download the evidence pack')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->visible($officer)
                    ->action(function (SepaSanctionsReport $record): ?StreamedResponse {
                        try {
                            $pack = app(SanctionsReportPack::class)->build($record, SepaPaymentResource::operator());
                        } catch (SepaOperatorRefused $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return null;
                        }

                        return response()->streamDownload(function () use ($pack): void {
                            echo $pack;
                        }, 'sanctions-report-' . $record->uuid . '.md', ['Content-Type' => 'text/markdown; charset=UTF-8']);
                    }),
            ]);
    }

    private static function attempt(callable $action): void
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
            'index' => Pages\ListSepaSanctionsReports::route('/'),
        ];
    }
}
