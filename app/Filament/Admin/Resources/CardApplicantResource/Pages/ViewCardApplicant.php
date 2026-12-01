<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\CardApplicantResource\Pages;

use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Providers\CardProviderException;
use App\Domain\CardIssuance\Providers\Lepo\LepoCardOnboarding;
use App\Filament\Admin\Resources\CardApplicantResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Log;

class ViewCardApplicant extends ViewRecord
{
    protected static string $resource = CardApplicantResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('readFromLepo')
                ->label('Read Status From Lepo')
                ->icon('heroicon-o-arrow-path')
                ->visible(fn (Cardholder $record): bool => $record->provider === 'lepo' && $record->issuer_cardholder_id !== null)
                ->requiresConfirmation()
                ->modalHeading('Read the identity-check status from Lepo?')
                ->modalDescription('This reads the status from Lepo. If Lepo approved the check, it also opens the funding account at Lepo and saves the deposit addresses. The app and the webhook do the same, and repeating it is safe.')
                ->action(function (Cardholder $record): void {
                    $this->readFromLepo($record);
                }),
        ];
    }

    private function readFromLepo(Cardholder $record): void
    {
        try {
            $step = app(LepoCardOnboarding::class)->syncOnboarding($record, waitSeconds: 10);
        } catch (CardProviderException | LockTimeoutException $e) {
            Log::warning('admin.cards.read_from_lepo_failed', [
                'operator_id'   => auth()->id(),
                'cardholder_id' => $record->id,
                'reason'        => $e->getMessage(),
            ]);

            Notification::make()
                ->title('Lepo could not be read')
                ->body('Nothing was changed. Try again in a minute. The scheduled check also tries every five minutes.')
                ->danger()
                ->send();

            return;
        }

        Log::info('admin.cards.read_from_lepo', [
            'operator_id'   => auth()->id(),
            'cardholder_id' => $record->id,
            'kyc_status'    => $record->kyc_status,
            'step'          => $step,
        ]);

        Notification::make()
            ->title('Status read from Lepo')
            ->body(sprintf(
                'Lepo says the identity check is "%s". The app now shows "%s".',
                CardApplicantResource::kycLabel($record->kyc_status),
                CardApplicantResource::stepLabel($step),
            ))
            ->success()
            ->send();
    }
}
