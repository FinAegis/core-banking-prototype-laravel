<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Services\ClearanceReview;
use App\Domain\Sepa\Services\HeldPaymentDeadlines;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\Sepa\Services\SepaOperatorActions;
use App\Domain\Sepa\Services\SepaRecallService;
use App\Filament\Admin\Resources\SepaExceptionResource\Pages;
use App\Filament\Admin\Traits\RespectsModuleVisibility;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

/**
 * The SEPA operator queue: cases that need a person, with the actions to
 * close them. Hidden while SEPA is off.
 */
class SepaExceptionResource extends Resource
{
    use RespectsModuleVisibility {
        shouldRegisterNavigation as moduleShowsNavigation;
    }

    /** Reasons for refusing a recall from another bank (camt.029). */
    protected static ?string $model = SepaException::class;

    protected static ?string $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?string $navigationGroup = 'Banking';

    protected static ?string $navigationLabel = 'SEPA cases';

    protected static ?string $modelLabel = 'SEPA case';

    protected static ?int $navigationSort = 41;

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

    public static function table(Table $table): Table
    {
        $open = fn (SepaException $record): bool => $record->status === SepaException::OPEN;

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('type')->badge()->searchable(),
                Tables\Columns\TextColumn::make('payment.uuid')
                    ->label('Payment')
                    ->limit(8)
                    ->placeholder('—')
                    ->url(fn (SepaException $record): ?string => $record->payment instanceof SepaPayment
                        ? SepaPaymentResource::getUrl('view', ['record' => $record->payment])
                        : null),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->color(fn (string $state): string => $state === SepaException::OPEN ? 'warning' : 'gray'),
                Tables\Columns\TextColumn::make('created_at')->label('Opened')->dateTime('Y-m-d H:i')->sortable(),
                Tables\Columns\TextColumn::make('working_days_open')
                    ->label('Working days open')
                    // Only a check of held money has these time limits; other
                    // cases may stay open on purpose.
                    ->state(fn (SepaException $record): ?int => $record->type === 'screening_hit' && $record->status === SepaException::OPEN && $record->created_at !== null ? HeldPaymentDeadlines::workingDaysSince($record->created_at) : null)
                    ->placeholder('—')
                    ->badge()
                    ->color(fn (?int $state): string => match (true) {
                        $state === null                                 => 'gray',
                        $state >= HeldPaymentDeadlines::alertAfter()    => 'danger',
                        $state >= HeldPaymentDeadlines::escalateAfter() => 'warning',
                        default                                         => 'gray',
                    }),
                Tables\Columns\TextColumn::make('note')->limit(60)->placeholder('—')
                    ->tooltip(fn (SepaException $record): ?string => $record->note),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options([SepaException::OPEN => 'open', SepaException::RESOLVED => 'resolved'])
                    ->default(SepaException::OPEN),
                SelectFilter::make('type')->options(fn (): array => SepaException::query()->distinct()->orderBy('type')->pluck('type', 'type')->all()),
            ])
            ->actions([
                Action::make('details')
                    ->label('Details')
                    ->icon('heroicon-o-document-text')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(fn (SepaException $record): HtmlString => self::detailsHtml($record)),
                Action::make('resolve')
                    ->label('Resolve')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (SepaException $record): bool => $open($record) && $record->type !== 'recall_received')
                    ->modalDescription('Resolve the case after you dealt with it. This moves no money.')
                    ->form([
                        Textarea::make('note')->label('What was checked or done')->required()->maxLength(2000),
                    ])
                    ->action(fn (SepaException $record, array $data) => SepaPaymentResource::attempt(function () use ($record, $data): void {
                        $resolved = app(SepaExceptionQueue::class)->resolve($record, SepaPaymentResource::operator(), (string) $data['note']);
                        $resolved
                            ? Notification::make()->title('The case is resolved.')->success()->send()
                            : Notification::make()->title('This case was already resolved.')->warning()->send();
                    })),
                Action::make('answerRecall')
                    ->label('Answer recall')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('warning')
                    ->visible(fn (SepaException $record): bool => $open($record) && $record->type === 'recall_received')
                    ->modalDescription('Another bank asks for this payment back. Accepting takes the money from the customer\'s account and sends it back. Refusing keeps it with the customer.')
                    ->form([
                        Radio::make('decision')
                            ->label('Answer')
                            ->options(['accept' => 'Accept and send the money back', 'refuse' => 'Refuse'])
                            ->required()
                            ->live(),
                        Select::make('reason')
                            ->label('Reason for refusing')
                            ->options(self::refusalReasonOptions())
                            ->visible(fn (Get $get): bool => $get('decision') === 'refuse')
                            ->required(fn (Get $get): bool => $get('decision') === 'refuse'),
                    ])
                    ->action(fn (SepaException $record, array $data) => SepaPaymentResource::attempt(function () use ($record, $data): void {
                        $accept = ($data['decision'] ?? null) === 'accept';
                        $done = app(SepaRecallService::class)->answerIncoming($record, $accept, $accept ? null : (string) ($data['reason'] ?? 'CUST'), SepaPaymentResource::operator());
                        $done
                            ? Notification::make()->title('The recall was answered.')->success()->send()
                            : Notification::make()->title('The recall could not be answered. The case note says why.')->warning()->send();
                    })),
                Action::make('resendAnswer')
                    ->label('Send answer again')
                    ->icon('heroicon-o-paper-airplane')
                    ->visible(fn (SepaException $record): bool => $open($record)
                        && $record->type === 'answer_not_sent'
                        && $record->payment instanceof SepaPayment
                        && $record->payment->scheme === SepaScheme::Sct)
                    ->requiresConfirmation()
                    ->modalDescription('This sends our stored answer to the payment system again.')
                    ->action(fn (SepaException $record) => SepaPaymentResource::attempt(function () use ($record): void {
                        $sent = app(SepaOperatorActions::class)->resendAnswer($record, SepaPaymentResource::operator());
                        $sent
                            ? Notification::make()->title('The answer was sent and the case is resolved.')->success()->send()
                            : Notification::make()->title('The answer could not be sent. The case note has the error.')->danger()->send();
                    })),
                Action::make('renew_clearance')
                    ->label('Renew clearance')
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (SepaException $record): bool => $open($record)
                        && in_array($record->type, [ClearanceReview::CASE_SUSPENDED, ClearanceReview::CASE_DUE], true))
                    ->modalDescription('Renew the clearance only after comparing the person with the list entry as it stands now. Another administrator with the compliance officer role approves the renewal.')
                    ->form([
                        Textarea::make('note')->label('What you compared, and why it is still another person')->required()->maxLength(2000),
                    ])
                    ->action(fn (SepaException $record, array $data) => SepaPaymentResource::attempt(function () use ($record, $data): void {
                        $clearance = SepaScreeningClearance::query()->find((int) ($record->details['clearance_id'] ?? 0));
                        if (! $clearance instanceof SepaScreeningClearance) {
                            Notification::make()->title('The clearance of this case does not exist any more.')->danger()->send();

                            return;
                        }
                        if (SepaApprovals::required()) {
                            app(SepaApprovals::class)->request(SepaApprovals::RENEW_CLEARANCE, $clearance, (string) $data['note'], SepaPaymentResource::operator(), SepaApprovals::VIA_PANEL);
                            Notification::make()->title('The renewal waits for a second approval.')->body(SepaApprovals::PENDING_TEXT)->success()->send();

                            return;
                        }
                        app(ClearanceReview::class)->renew($clearance, SepaPaymentResource::operator(), (string) $data['note']);
                        Notification::make()->title('The clearance is renewed.')->success()->send();
                    })),
            ]);
    }

    /**
     * The recall refusal reasons of SepaRecallService, the one list that the
     * command and the service use too, as "CODE: what it means".
     *
     * @return array<string, string>
     */
    private static function refusalReasonOptions(): array
    {
        $options = [];
        foreach (SepaRecallService::REFUSAL_REASONS as $code => $meaning) {
            $options[$code] = "{$code}: {$meaning}";
        }

        return $options;
    }

    /**
     * The case details as escaped JSON. A stored message (details.xml) is
     * left out of the JSON, where it would be one long line, and shown
     * escaped in its own folded block instead.
     */
    private static function detailsHtml(SepaException $case): HtmlString
    {
        $details = $case->details ?? [];
        $xml = is_string($details['xml'] ?? null) ? $details['xml'] : null;
        unset($details['xml']);

        $json = json_encode($details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $html = '<pre class="text-xs whitespace-pre-wrap break-all">' . e($json === false ? '{}' : $json) . '</pre>';

        if ($xml !== null) {
            $html .= '<details class="mt-4"><summary class="cursor-pointer text-sm font-medium">The stored message (XML)</summary>'
                . '<pre class="mt-2 max-h-96 overflow-auto text-xs whitespace-pre-wrap break-all">' . e($xml) . '</pre></details>';
        }

        return new HtmlString($html);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSepaExceptions::route('/'),
        ];
    }
}
