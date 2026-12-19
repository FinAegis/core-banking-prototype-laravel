<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaAccessRequest;
use App\Domain\Sepa\Services\SepaAccessRequests;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Filament\Admin\Resources\SepaAccessRequestResource\Pages;
use App\Filament\Admin\Traits\RespectsModuleVisibility;
use App\Models\User;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Customer requests for their sanctions screening records (legal review of
 * 2026-12-18, point S6). The data protection officer opens a request and
 * proposes what the customer may see; a compliance officer agrees or sends
 * it back. Open only to those two roles, because it shows sanctions
 * findings. Hidden while SEPA is off.
 */
class SepaAccessRequestResource extends Resource
{
    use RespectsModuleVisibility {
        shouldRegisterNavigation as moduleShowsNavigation;
    }

    protected static ?string $model = SepaAccessRequest::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-magnifying-glass';

    protected static ?string $navigationGroup = 'Banking';

    protected static ?string $navigationLabel = 'SEPA screening record requests';

    protected static ?string $modelLabel = 'screening record request';

    protected static ?string $pluralModelLabel = 'screening record requests';

    protected static ?int $navigationSort = 45;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return (bool) config('sepa.enabled', false)
            && $user instanceof User
            && SepaAccessRequests::canSee($user)
            && parent::canAccess();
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
        $isDpo = fn (): bool => Auth::user() instanceof User && SepaAccessRequests::isDataProtectionOfficer(Auth::user());
        $isSecond = fn (SepaAccessRequest $record): bool => $record->status === SepaAccessRequest::PROPOSED
            && Auth::user() instanceof User
            && SepaApprovals::canApprove(Auth::user())
            && $record->proposed_by !== Auth::id();

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('customer.name')->label('Customer')->placeholder('—'),
                Tables\Columns\TextColumn::make('received_on')->label('Asked on')->date('Y-m-d')->sortable(),
                Tables\Columns\TextColumn::make('status')->label('State')->badge()
                    ->formatStateUsing(fn (string $state): string => SepaAccessRequest::STATUSES[$state] ?? $state),
                Tables\Columns\TextColumn::make('outcome')->label('Decision')->wrap()->placeholder('—')
                    ->formatStateUsing(fn (?string $state): string => $state !== null ? (SepaAccessRequest::OUTCOMES[$state] ?? $state) : '—'),
                Tables\Columns\TextColumn::make('proposal_note')->label('Reason')->wrap()->limit(160)->placeholder('—'),
                Tables\Columns\TextColumn::make('return_note')->label('Sent back because')->wrap()->limit(160)->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('proposer.name')->label('Proposed by')->placeholder('—'),
                Tables\Columns\TextColumn::make('decider.name')->label('Agreed by')->placeholder('—'),
                Tables\Columns\TextColumn::make('decided_at')->label('Decided')->dateTime('Y-m-d H:i')->placeholder('—'),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('No customer has asked for their screening records.')
            ->emptyStateDescription('Open a request when a customer asks the data protection officer for the records we keep about their checks against sanctions lists.')
            ->actions([
                Action::make('review')
                    ->label('Download the records')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->action(fn (SepaAccessRequest $record): ?StreamedResponse => self::download(
                        fn (): string => app(SepaAccessRequests::class)->reviewCopy($record, SepaPaymentResource::operator()),
                        'screening-records-review-' . $record->uuid . '.json',
                    )),
                Action::make('propose')
                    ->label('Propose a decision')
                    ->icon('heroicon-o-scale')
                    ->visible(fn (SepaAccessRequest $record): bool => $record->status === SepaAccessRequest::OPEN && $isDpo())
                    ->modalHeading('Propose what the customer may see')
                    ->modalDescription('Data given to the Financial Crime Investigation Service is outside the right of access. A cleared false hit normally is not. A compliance officer then agrees to the decision or sends it back.')
                    ->form([
                        Radio::make('outcome')->label('What the customer may see')->options(SepaAccessRequest::OUTCOMES)->required(),
                        Textarea::make('note')->label('The reason, with the legal basis when something is withheld')->required()->maxLength(2000),
                    ])
                    ->action(fn (SepaAccessRequest $record, array $data) => self::attempt(function () use ($record, $data): void {
                        app(SepaAccessRequests::class)->propose($record, SepaPaymentResource::operator(), (string) $data['outcome'], (string) $data['note']);
                        Notification::make()->title('The decision is proposed. A compliance officer now agrees to it or sends it back.')->success()->send();
                    })),
                Action::make('agree')
                    ->label('Agree')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible($isSecond)
                    ->modalHeading('Agree to the proposed decision')
                    ->modalDescription(fn (SepaAccessRequest $record): string => 'The data protection officer proposes to ' . lcfirst(SepaAccessRequest::OUTCOMES[(string) $record->outcome] ?? 'decide') . '. Their reason follows. ' . $record->proposal_note)
                    ->form([
                        Textarea::make('note')->label('Note')->maxLength(2000),
                    ])
                    ->action(fn (SepaAccessRequest $record, array $data) => self::attempt(function () use ($record, $data): void {
                        app(SepaAccessRequests::class)->agree($record, SepaPaymentResource::operator(), (string) ($data['note'] ?? ''));
                        Notification::make()->title('The request is decided.')->success()->send();
                    })),
                Action::make('send_back')
                    ->label('Send back')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('warning')
                    ->visible($isSecond)
                    ->form([
                        Textarea::make('note')->label('Why the decision is sent back')->required()->maxLength(2000),
                    ])
                    ->action(fn (SepaAccessRequest $record, array $data) => self::attempt(function () use ($record, $data): void {
                        app(SepaAccessRequests::class)->sendBack($record, SepaPaymentResource::operator(), (string) $data['note']);
                        Notification::make()->title('The decision is sent back to the data protection officer.')->success()->send();
                    })),
                Action::make('customer_copy')
                    ->label('Download the copy for the customer')
                    ->icon('heroicon-o-document-arrow-down')
                    ->visible(fn (SepaAccessRequest $record): bool => $record->status === SepaAccessRequest::DECIDED
                        && $record->outcome !== SepaAccessRequest::SHOW_NONE
                        && $isDpo())
                    ->action(fn (SepaAccessRequest $record): ?StreamedResponse => self::download(
                        fn (): string => app(SepaAccessRequests::class)->customerCopy($record, SepaPaymentResource::operator()),
                        'screening-records-' . $record->uuid . '.json',
                    )),
            ]);
    }

    /**
     * @param callable(): string $build
     */
    private static function download(callable $build, string $name): ?StreamedResponse
    {
        try {
            $content = $build();
        } catch (SepaOperatorRefused $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return null;
        }

        return response()->streamDownload(function () use ($content): void {
            echo $content;
        }, $name, ['Content-Type' => 'application/json; charset=UTF-8']);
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
            'index' => Pages\ListSepaAccessRequests::route('/'),
        ];
    }
}
