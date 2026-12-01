<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Providers\Lepo;

use App\Domain\CardIssuance\Events\Broadcast\CardTransactionUpdated;
use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Providers\CardProviderException;
use App\Domain\CardIssuance\Services\CardPushNotifications;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Lepo card webhooks (card.created, card.activated, card.updated,
 * card.deleted, card.state_updated, card.transaction). The payloads carry
 * Lepo's card id and sometimes our card id, so the handler finds the card and
 * re-reads it from Lepo; a deleted card may no longer be readable and is
 * marked cancelled. A card.transaction also goes to the app, in the shape of
 * the transaction list, after the balance is read again.
 */
final class LepoCardWebhookHandler
{
    public const TYPES = ['card.created', 'card.activated', 'card.updated', 'card.deleted', 'card.state_updated'];

    public const TRANSACTION_TYPE = 'card.transaction';

    /** card.transaction records that change the card's state, not its money. */
    private const STATE_RECORDS = ['card_freeze', 'card_unfreeze'];

    public function __construct(
        private readonly LepoCardLifecycle $cards,
        private readonly LepoCardTransactionParser $parser,
        private readonly CardPushNotifications $pushes,
    ) {
    }

    /**
     * A payment, a fee, a decline or a reversal on a card. The balance is read
     * again from Lepo (best effort: the transaction is announced even when
     * Lepo cannot be read). Freeze and unfreeze records only refresh the card.
     *
     * @param  array<string, mixed>  $data
     */
    public function handleTransaction(array $data, string $eventId): void
    {
        $lepoCardId = $this->text($data['cardId'] ?? null);
        $card = $lepoCardId === null ? null : Card::query()->where('issuer', 'lepo')->where('issuer_card_token', $lepoCardId)->first();
        $card ??= $this->byOurId($data['externalCardId'] ?? null);

        if ($card === null || ! $card->isOpenAtProvider()) {
            Log::info('Lepo card transaction for an unknown card ignored', ['event_id' => $eventId]);

            return;
        }

        try {
            $this->cards->refresh($card);
        } catch (CardProviderException) {
            Log::warning('Lepo card transaction: the card could not be read again', ['event_id' => $eventId, 'card_id' => $card->id]);
        }

        $transaction = $this->parser->parse($data);
        if (in_array($transaction['provider_type'], self::STATE_RECORDS, true)) {
            return;
        }

        CardTransactionUpdated::dispatch((int) $card->user_id, $card->id, $transaction, $card->balance_cents === null ? null : (int) $card->balance_cents);
        $this->pushes->transactionDeclined($card, $transaction);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, string $eventId, string $type): void
    {
        $lepoCardId = $this->text($data['cardId'] ?? $data['id'] ?? null);

        $card = $lepoCardId === null ? null : Card::query()->where('issuer', 'lepo')->where('issuer_card_token', $lepoCardId)->first();
        $card ??= $this->byOurId($data['externalCardId'] ?? null);
        if ($card === null && $type === 'card.created' && $lepoCardId !== null) {
            $card = $this->waitingCardOf($data['userId'] ?? null);
        }

        if ($card === null) {
            Log::info('Lepo card webhook for an unknown card ignored', ['event_id' => $eventId, 'type' => $type]);

            return;
        }

        if (! $card->isOpenAtProvider() && $lepoCardId !== null) {
            $card->forceFill(['issuer_card_token' => $lepoCardId])->save();
        }

        if ($type === 'card.deleted') {
            $this->cards->sync($card, ['status' => 'CANCELLED']);

            return;
        }

        if ($card->isOpenAtProvider()) {
            $this->cards->refresh($card);
        }
    }

    private function byOurId(mixed $id): ?Card
    {
        return is_string($id) && Str::isUuid($id) ? Card::query()->whereKey($id)->where('issuer', 'lepo')->first() : null;
    }

    /**
     * A card Lepo created without our id: the one card of this Lepo user that
     * is still waiting to be opened (one card per user keeps it unambiguous).
     */
    private function waitingCardOf(mixed $lepoUserId): ?Card
    {
        $userId = $this->text($lepoUserId);
        $cardholder = $userId === null ? null : Cardholder::query()->where('provider', 'lepo')->where('issuer_cardholder_id', $userId)->first();
        if ($cardholder === null) {
            return null;
        }

        $waiting = Card::query()
            ->where('cardholder_id', $cardholder->id)
            ->where('issuer', 'lepo')
            ->whereNull('issuer_card_token')
            ->where('status', Card::STATUS_PENDING)
            ->get();

        return $waiting->count() === 1 ? $waiting->first() : null;
    }

    private function text(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
