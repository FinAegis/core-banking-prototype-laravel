<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Models\SepaApproval;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Filament\Admin\Resources\SepaApprovalResource\Pages;
use App\Filament\Admin\Traits\RespectsModuleVisibility;
use App\Models\User;
use Closure;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * SEPA decisions that wait for a second approval (legal review of
 * 2026-12-18, point M8): releasing frozen money, sending a held payment and
 * clearing a customer hit. Another administrator with the compliance officer
 * role approves or refuses them here; the one who asked can withdraw them.
 * Hidden while SEPA is off.
 */
class SepaApprovalResource extends Resource
{
    use RespectsModuleVisibility {
        shouldRegisterNavigation as moduleShowsNavigation;
    }

    protected static ?string $model = SepaApproval::class;

    protected static ?string $navigationIcon = 'heroicon-o-hand-raised';

    protected static ?string $navigationGroup = 'Banking';

    protected static ?string $navigationLabel = 'SEPA approvals';

    protected static ?string $modelLabel = 'SEPA approval';

    protected static ?int $navigationSort = 42;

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
        $open = SepaApproval::query()->whereIn('status', [SepaApproval::PENDING, SepaApproval::EXECUTING])->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        $pending = fn (SepaApproval $record): bool => $record->status === SepaApproval::PENDING;

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('action')
                    ->label('Decision')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => SepaApprovals::LABELS[$state] ?? $state),
                Tables\Columns\TextColumn::make('subject_key')
                    ->label('About')
                    ->formatStateUsing(fn (SepaApproval $record): string => self::subject($record))
                    ->url(fn (SepaApproval $record): ?string => $record->payment instanceof SepaPayment
                        ? SepaPaymentResource::getUrl('view', ['record' => $record->payment])
                        : null),
                Tables\Columns\TextColumn::make('requester.name')->label('Asked by')->placeholder('—'),
                Tables\Columns\TextColumn::make('requested_via')->label('From')
                    ->formatStateUsing(fn (string $state): string => $state === SepaApprovals::VIA_CONSOLE ? 'command line' : 'admin panel')
                    ->description(fn (SepaApproval $record): ?string => $record->confirmed_at === null ? 'not confirmed yet' : null),
                Tables\Columns\TextColumn::make('note')->label('What was checked')->wrap()->limit(160)
                    ->description(fn (SepaApproval $record): ?string => self::authorisationText($record))
                    ->tooltip(fn (SepaApproval $record): string => $record->note),
                Tables\Columns\TextColumn::make('created_at')->label('Asked')->since()->sortable()
                    ->tooltip(fn (SepaApproval $record): string => $record->created_at->format('Y-m-d H:i')),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        SepaApproval::PENDING   => 'waiting',
                        SepaApproval::EXECUTING => 'running',
                        SepaApproval::REJECTED  => 'refused',
                        default                 => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        SepaApproval::PENDING, SepaApproval::EXECUTING => 'warning',
                        SepaApproval::APPROVED                         => 'success',
                        SepaApproval::FAILED                           => 'danger',
                        default                                        => 'gray',
                    }),
                Tables\Columns\TextColumn::make('decider.name')->label('Decided by')->placeholder('—'),
                Tables\Columns\TextColumn::make('error')->label('Why it failed')->limit(60)->placeholder('—')
                    ->tooltip(fn (SepaApproval $record): ?string => $record->error),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                // "open" also shows an approval that is running, or that
                // stopped halfway and waits to be closed.
                SelectFilter::make('status')
                    ->options([
                        'open'                 => 'open',
                        SepaApproval::APPROVED => 'approved',
                        SepaApproval::REJECTED => 'refused',
                        SepaApproval::FAILED   => 'failed',
                    ])
                    ->default('open')
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'open'   => $query->whereIn('status', [SepaApproval::PENDING, SepaApproval::EXECUTING]),
                        default  => $query->where('status', (string) $data['value']),
                    }),
            ])
            ->actions([
                Action::make('confirm')
                    ->label('Confirm my request')
                    ->icon('heroicon-o-finger-print')
                    ->visible(fn (SepaApproval $record): bool => $pending($record)
                        && $record->confirmed_at === null
                        && Auth::id() === $record->requested_by)
                    ->requiresConfirmation()
                    ->modalDescription('You asked for this decision on the command line. Confirming it here shows that the request is yours. Then another administrator with the compliance officer role can approve it.')
                    ->action(fn (SepaApproval $record) => self::attempt(function () use ($record): void {
                        app(SepaApprovals::class)->confirm($record, SepaPaymentResource::operator());
                        Notification::make()->title('The request is confirmed and waits for approval.')->success()->send();
                    })),
                Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (SepaApproval $record): bool => $pending($record)
                        && $record->confirmed_at !== null
                        && ($user = Auth::user()) instanceof User
                        && $user->id !== $record->requested_by
                        && SepaApprovals::canApprove($user))
                    ->modalHeading('Approve this decision?')
                    ->modalDescription('Approving carries out the decision now, with you as the operator. Check the payment or the customer and the note first.')
                    ->form([
                        Textarea::make('note')->label('What you checked')->required()->maxLength(2000),
                    ])
                    ->action(fn (SepaApproval $record, array $data) => self::attempt(function () use ($record, $data): void {
                        app(SepaApprovals::class)->approve($record, SepaPaymentResource::operator(), (string) $data['note']);
                        Notification::make()->title('The decision was approved and carried out.')->success()->send();
                    })),
                Action::make('reject')
                    ->label(fn (SepaApproval $record): string => Auth::id() === $record->requested_by ? 'Withdraw' : 'Refuse')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->visible(fn (SepaApproval $record): bool => $pending($record)
                        && ($user = Auth::user()) instanceof User
                        && ($user->id === $record->requested_by || SepaApprovals::canApprove($user)))
                    ->modalDescription('Nothing moves. The payment or the customer stays as it is.')
                    ->form([
                        Textarea::make('note')->label('Why')->required()->maxLength(2000),
                    ])
                    ->action(fn (SepaApproval $record, array $data) => self::attempt(function () use ($record, $data): void {
                        app(SepaApprovals::class)->reject($record, SepaPaymentResource::operator(), (string) $data['note']);
                        Notification::make()->title('The request was closed without a decision.')->success()->send();
                    })),
                Action::make('close_unfinished')
                    ->label('Close as unfinished')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->color('warning')
                    ->visible(fn (SepaApproval $record): bool => $record->status === SepaApproval::EXECUTING
                        && $record->updated_at->lte(now()->subMinutes(SepaApprovals::UNFINISHED_AFTER_MINUTES))
                        && ($user = Auth::user()) instanceof User
                        && SepaApprovals::canApprove($user))
                    ->modalHeading('Close this approval as unfinished?')
                    ->modalDescription('The approval stopped while the decision was running. Look at the payment or the customer first, because the money may have moved. Closing it lets an operator ask for the decision again.')
                    ->form([
                        Textarea::make('note')->label('What you found')->required()->maxLength(2000),
                    ])
                    ->action(fn (SepaApproval $record, array $data) => self::attempt(function () use ($record, $data): void {
                        app(SepaApprovals::class)->closeUnfinished($record, SepaPaymentResource::operator(), (string) $data['note']);
                        Notification::make()->title('The approval was closed as unfinished.')->success()->send();
                    })),
            ]);
    }

    private static function subject(SepaApproval $record): string
    {
        if ($record->payment instanceof SepaPayment) {
            return 'Payment ' . mb_substr($record->payment->uuid, 0, 8) . ', ' . SepaPaymentResource::amount($record->payment);
        }
        if ($record->clearance instanceof SepaScreeningClearance) {
            return 'Clearance of ' . $record->clearance->subject_name . ' for list entry ' . $record->clearance->entity_key;
        }
        if ($record->customer instanceof User) {
            $entry = $record->context['entity_key'] ?? null;
            $confirmed = ($record->context['confirmed'] ?? false) === true;

            return 'Customer ' . $record->customer->name
                . (is_string($entry) ? ', list entry ' . $entry : '')
                . ($confirmed ? ', confirmed hit' : '');
        }

        return $record->subject_key;
    }

    private static function attempt(Closure $action): void
    {
        try {
            $action();
        } catch (SepaOperatorRefused | SepaPaymentRefused | TransportException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSepaApprovals::route('/'),
        ];
    }

    /**
     * What the approver must check for a release of money whose freeze was
     * confirmed (legal review point M4).
     */
    private static function authorisationText(SepaApproval $record): ?string
    {
        if ($record->action !== SepaApprovals::RELEASE_FROZEN || ! isset($record->payment?->metadata['freeze_decision'])) {
            return null;
        }
        $reference = $record->context['authorisation'] ?? null;

        return is_string($reference)
            ? 'The freeze of this money was confirmed as a true match. The number of the authority\'s authorisation is ' . $reference . '. Check it with the authority before you approve.'
            : 'The freeze of this money was confirmed as a true match, and this request has no authorisation from the authority. Refuse it.';
    }
}
