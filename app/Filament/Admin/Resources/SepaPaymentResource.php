<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Finventi\FinventiSigning;
use App\Domain\Sepa\Models\SepaEvent;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Domain\Sepa\Services\SepaFreezeDecisions;
use App\Domain\Sepa\Services\SepaOperatorActions;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Services\SepaRecallService;
use App\Filament\Admin\Resources\SepaPaymentResource\Pages;
use App\Filament\Admin\Traits\RespectsModuleVisibility;
use App\Models\User;
use Closure;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * SEPA payments for operators: the list, one payment with its event stream,
 * and the actions an operator may take (recall, status inquiry, decide).
 * Hidden while SEPA is off.
 */
class SepaPaymentResource extends Resource
{
    use RespectsModuleVisibility {
        shouldRegisterNavigation as moduleShowsNavigation;
    }

    protected static ?string $model = SepaPayment::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?string $navigationGroup = 'Banking';

    protected static ?string $navigationLabel = 'SEPA payments';

    protected static ?string $modelLabel = 'SEPA payment';

    protected static ?int $navigationSort = 40;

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

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function schemeLabel(SepaScheme $scheme): string
    {
        return match ($scheme) {
            SepaScheme::Sct     => 'ordinary',
            SepaScheme::SctInst => 'instant',
            SepaScheme::SddCore => 'direct debit',
            SepaScheme::Swift   => 'SWIFT',
            SepaScheme::T2      => 'T2',
        };
    }

    public static function amount(SepaPayment $payment): string
    {
        return bcdiv((string) $payment->amount_cents, '100', 2) . ' ' . $payment->currency;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('uuid')
                    ->label('Payment')
                    ->limit(8)
                    ->copyable()
                    ->tooltip(fn (SepaPayment $record): string => $record->uuid)
                    ->searchable(),
                Tables\Columns\TextColumn::make('direction')
                    ->formatStateUsing(fn (SepaDirection $state): string => $state->value),
                Tables\Columns\TextColumn::make('scheme')
                    ->formatStateUsing(fn (SepaScheme $state): string => self::schemeLabel($state)),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (SepaPaymentStatus $state): string => $state->value)
                    ->color(fn (SepaPaymentStatus $state): string => match ($state) {
                        SepaPaymentStatus::Settled, SepaPaymentStatus::Credited                               => 'success',
                        SepaPaymentStatus::Pending, SepaPaymentStatus::Submitted, SepaPaymentStatus::Received => 'info',
                        SepaPaymentStatus::Unknown, SepaPaymentStatus::Frozen, SepaPaymentStatus::Held        => 'warning',
                        SepaPaymentStatus::Rejected                                                           => 'danger',
                        SepaPaymentStatus::Returned                                                           => 'gray',
                    }),
                Tables\Columns\TextColumn::make('amount_cents')
                    ->label('Amount')
                    ->formatStateUsing(fn (SepaPayment $record): string => self::amount($record))
                    ->alignEnd()
                    ->sortable(),
                Tables\Columns\TextColumn::make('counterparty_name')
                    ->label('Other party')
                    ->state(fn (SepaPayment $record): string => $record->direction === SepaDirection::Outgoing ? $record->creditor_name : $record->debtor_name),
                Tables\Columns\TextColumn::make('counterparty_iban')
                    ->label('Other party IBAN')
                    ->state(fn (SepaPayment $record): string => $record->direction === SepaDirection::Outgoing ? $record->creditor_iban : $record->debtor_iban),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('Y-m-d H:i')
                    ->sortable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')->options(collect(SepaPaymentStatus::cases())->mapWithKeys(fn (SepaPaymentStatus $s): array => [$s->value => $s->value])->all()),
                SelectFilter::make('direction')->options(['outgoing' => 'outgoing', 'incoming' => 'incoming']),
                SelectFilter::make('scheme')->options(['sct' => 'ordinary', 'sct_inst' => 'instant', 'sdd_core' => 'direct debit', 'swift' => 'SWIFT', 't2' => 'T2']),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Action::make('recall')
                    ->label('Recall')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('warning')
                    ->visible(fn (SepaPayment $record): bool => $record->direction === SepaDirection::Outgoing && $record->status === SepaPaymentStatus::Settled)
                    ->modalHeading('Ask the receiving bank to send this payment back?')
                    ->modalDescription('A recall is a request. The receiving bank and its customer decide, and the money comes back only if they agree.')
                    ->form([
                        Select::make('reason')
                            ->label('Reason')
                            ->options(array_combine(SepaRecallService::REASONS, SepaRecallService::REASONS))
                            ->required(),
                    ])
                    ->action(fn (SepaPayment $record, array $data) => self::attempt(function () use ($record, $data): void {
                        app(SepaRecallService::class)->recallOutgoing($record, (string) $data['reason'], self::operator());
                        Notification::make()->title('The recall was sent.')->success()->send();
                    })),
                Action::make('sign')
                    ->label('Sign')
                    ->icon('heroicon-o-pencil-square')
                    ->color('warning')
                    ->visible(fn (SepaPayment $record): bool => FinventiSigning::isConfigured() && FinventiSigning::awaitsSignature($record))
                    ->requiresConfirmation()
                    ->modalHeading('Sign this payment?')
                    ->modalDescription('The payment system holds this payment until it is signed. Check the receiver, the IBAN and the amount first. Once signed, the payment is sent.')
                    ->action(fn (SepaPayment $record) => self::attempt(function () use ($record): void {
                        app(FinventiSigning::class)->sign($record, self::operator());
                        Notification::make()->title('The payment was signed.')->success()->send();
                    })),
                Action::make('cancelHeld')
                    ->label('Cancel')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (SepaPayment $record): bool => FinventiSigning::awaitsSignature($record))
                    ->requiresConfirmation()
                    ->modalHeading('Cancel this payment?')
                    ->modalDescription('The payment system holds this payment for a signature and has not sent it. Cancelling it there gives the money back to the customer.')
                    ->action(fn (SepaPayment $record) => self::attempt(function () use ($record): void {
                        app(FinventiSigning::class)->cancel($record, self::operator());
                        Notification::make()->title('The payment was cancelled and the customer was refunded.')->success()->send();
                    })),
                Action::make('inquire')
                    ->label('Ask for status')
                    ->icon('heroicon-o-question-mark-circle')
                    ->visible(fn (SepaPayment $record): bool => $record->scheme === SepaScheme::SctInst && $record->status === SepaPaymentStatus::Unknown)
                    ->requiresConfirmation()
                    ->modalDescription('This asks the payment system for the status of this instant payment. The answer updates the payment when it arrives.')
                    ->action(fn (SepaPayment $record) => self::attempt(function () use ($record): void {
                        app(SepaPaymentService::class)->inquire($record);
                        Notification::make()->title('The status inquiry was sent.')->success()->send();
                    })),
                Action::make('decide')
                    ->label('Decide')
                    ->icon('heroicon-o-scale')
                    ->color('danger')
                    ->visible(fn (SepaPayment $record): bool => SepaOperatorActions::outcomesFor($record) !== [])
                    ->modalHeading('Decide this payment')
                    ->modalDescription('Do this only after checking the payment with the payment system. A rejected payment we sent gives the money back to the customer.')
                    ->form(fn (SepaPayment $record): array => [
                        Select::make('outcome')
                            ->label('Outcome')
                            ->options(array_combine(SepaOperatorActions::outcomesFor($record), SepaOperatorActions::outcomesFor($record)))
                            ->required(),
                        Textarea::make('note')
                            ->label('What was checked')
                            ->required()
                            ->maxLength(2000),
                        TextInput::make('authorisation')
                            ->label('The number of the authority\'s authorisation')
                            ->helperText('This money was confirmed as frozen under sanctions law. It is released only with an authorisation from the Financial Crime Investigation Service.')
                            ->visible(isset($record->metadata['freeze_decision']))
                            ->required()
                            ->maxLength(100),
                    ])
                    ->action(fn (SepaPayment $record, array $data) => self::attempt(function () use ($record, $data): void {
                        $authorisation = isset($data['authorisation']) ? (string) $data['authorisation'] : null;
                        // Releasing frozen money and sending a held payment are
                        // only requested here; another administrator with the
                        // compliance officer role approves them.
                        $needs = SepaApprovals::forDecision($record, (string) $data['outcome']);
                        if ($needs !== null && SepaApprovals::required()) {
                            app(SepaApprovals::class)->request($needs, $record, (string) $data['note'], self::operator(), SepaApprovals::VIA_PANEL, $authorisation);
                            Notification::make()->title('The decision waits for a second approval.')->body(SepaApprovals::PENDING_TEXT)->success()->send();

                            return;
                        }

                        $decided = app(SepaOperatorActions::class)->decide($record, (string) $data['outcome'], self::operator(), (string) $data['note'], null, $authorisation);
                        $decided
                            ? Notification::make()->title('The payment was decided.')->success()->send()
                            : Notification::make()->title('The payment changed while it was being decided. Look at it again.')->warning()->send();
                    })),
                Action::make('confirmFreeze')
                    ->label(fn (SepaPayment $record): string => isset($record->metadata['freeze_decision']) ? 'Change the customer message' : 'Confirm the freeze')
                    ->icon('heroicon-o-lock-closed')
                    ->color('danger')
                    ->visible(fn (SepaPayment $record): bool => $record->direction === SepaDirection::Incoming
                        && $record->status === SepaPaymentStatus::Frozen
                        && Auth::user() instanceof User
                        && SepaApprovals::canApprove(Auth::user()))
                    ->modalHeading('Confirm that this money stays frozen')
                    ->modalDescription('Do this when the match is true. The money stays frozen, the case closes, and the customer sees the message you choose. Nothing is released.')
                    ->fillForm(fn (SepaPayment $record): array => [
                        // A change starts from the message chosen before, so
                        // a neutral message is never switched back by accident.
                        'notice' => ($record->metadata['freeze_decision'] ?? [])['notice'] ?? SepaFreezeDecisions::NOTICE_SANCTIONS,
                    ])
                    ->form([
                        Radio::make('notice')
                            ->label('What the customer is told')
                            ->options(SepaFreezeDecisions::NOTICES)
                            ->required(),
                        Textarea::make('note')
                            ->label('Why the match is true')
                            ->required()
                            ->maxLength(2000),
                    ])
                    ->action(fn (SepaPayment $record, array $data) => self::attempt(function () use ($record, $data): void {
                        app(SepaFreezeDecisions::class)->confirm($record, self::operator(), (string) $data['note'], (string) $data['notice']);
                        Notification::make()->title('The freeze is confirmed.')->success()->send();
                    })),
            ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make('Payment')->columns(3)->schema([
                TextEntry::make('uuid')->label('Payment'),
                TextEntry::make('direction')->formatStateUsing(fn (SepaDirection $state): string => $state->value),
                TextEntry::make('scheme')->formatStateUsing(fn (SepaScheme $state): string => self::schemeLabel($state)),
                TextEntry::make('status')->badge()->formatStateUsing(fn (SepaPaymentStatus $state): string => $state->value),
                TextEntry::make('amount_cents')->label('Amount')->formatStateUsing(fn (SepaPayment $record): string => self::amount($record)),
                TextEntry::make('reason_code')->label('Reason')->placeholder('—'),
                TextEntry::make('debtor_name')->label('Payer'),
                TextEntry::make('debtor_iban')->label('Payer IBAN'),
                TextEntry::make('account_uuid')->label('Account')->placeholder('—'),
                TextEntry::make('creditor_name')->label('Payee'),
                TextEntry::make('creditor_iban')->label('Payee IBAN'),
                TextEntry::make('creditor_bic')->label('Payee BIC')->placeholder('—'),
                TextEntry::make('remittance_info')->label('Remittance')->placeholder('—'),
                TextEntry::make('end_to_end_id')->label('End-to-end id'),
                TextEntry::make('message_id')->label('Message id'),
                TextEntry::make('created_at')->label('Created')->dateTime('Y-m-d H:i:s'),
                TextEntry::make('settled_at')->label('Settled')->dateTime('Y-m-d H:i:s')->placeholder('—'),
                TextEntry::make('rejected_at')->label('Rejected')->dateTime('Y-m-d H:i:s')->placeholder('—'),
            ]),
            Section::make('Details')->schema([
                TextEntry::make('metadata')
                    ->label('')
                    ->state(fn (SepaPayment $record): string => self::metadataJson($record))
                    ->extraAttributes(['class' => 'font-mono text-xs whitespace-pre-wrap']),
            ]),
            Section::make('History')->schema([
                RepeatableEntry::make('history')
                    ->label('')
                    ->state(fn (SepaPayment $record): array => self::history($record))
                    ->columns(5)
                    ->schema([
                        TextEntry::make('version')->label('#'),
                        TextEntry::make('from')->label('From')->placeholder('—'),
                        TextEntry::make('to')->label('To'),
                        TextEntry::make('reason')->label('Reason')->placeholder('—'),
                        TextEntry::make('at')->label('Time'),
                    ]),
            ]),
        ]);
    }

    /**
     * The payment's state changes from its event stream, oldest first.
     *
     * @return list<array{version: int, from: string|null, to: string, reason: string|null, at: string}>
     */
    public static function history(SepaPayment $payment): array
    {
        $rows = [];
        foreach (SepaEvent::query()->where('aggregate_uuid', $payment->uuid)->orderBy('aggregate_version')->get() as $event) {
            $props = $event->event_properties;
            if (! isset($props['to']) || ! is_string($props['to'])) {
                continue;
            }
            $rows[] = [
                'version' => (int) $event->aggregate_version,
                'from'    => isset($props['from']) && is_string($props['from']) ? $props['from'] : null,
                'to'      => $props['to'],
                'reason'  => isset($props['reasonCode']) && is_string($props['reasonCode']) ? $props['reasonCode'] : null,
                'at'      => Carbon::parse((string) $event->getRawOriginal('created_at'))->format('Y-m-d H:i:s'),
            ];
        }

        return $rows;
    }

    /**
     * The metadata as readable JSON, without any stored message.
     */
    private static function metadataJson(SepaPayment $payment): string
    {
        $strip = function (mixed $value) use (&$strip): mixed {
            if (! is_array($value)) {
                return $value;
            }
            $clean = [];
            foreach ($value as $key => $item) {
                if (is_string($key) && str_contains(strtolower($key), 'xml')) {
                    continue;
                }
                $clean[$key] = $strip($item);
            }

            return $clean;
        };

        $json = json_encode($strip($payment->metadata ?? []), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $json === false ? '{}' : $json;
    }

    public static function operator(): User
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            throw new SepaOperatorRefused('Only an admin can handle SEPA payments.');
        }

        return $user;
    }

    /**
     * Run an operator action and show a refusal or a failed send as a
     * notification instead of an error page.
     */
    public static function attempt(Closure $action): void
    {
        try {
            $action();
        } catch (SepaOperatorRefused | TransportException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSepaPayments::route('/'),
            'view'  => Pages\ViewSepaPayment::route('/{record}'),
        ];
    }
}
