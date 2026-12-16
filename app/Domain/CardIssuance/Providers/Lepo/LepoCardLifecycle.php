<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Providers\Lepo;

use App\Domain\CardIssuance\Events\Broadcast\CardStateChanged;
use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Models\CardStaffFreeze;
use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\CardIssuance\Models\CardWithdrawal;
use App\Domain\CardIssuance\Providers\CardProviderException;
use App\Domain\CardIssuance\Services\CardPushNotifications;
use App\Infrastructure\Lepo\LepoApiException;
use App\Infrastructure\Lepo\LepoClient;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lepo virtual cards and the local `cards` row that mirrors each one.
 *
 * A card row exists before Lepo opens the card: the card opens after the
 * first top-up (plan 4 calls open()), because Lepo takes the issue fee from
 * the user's balance. Lepo amounts are decimal strings; the row keeps cents.
 * Card numbers and security codes never reach this class (the client masks
 * them); the card-details page shows them through Interlace Widget.js.
 */
final class LepoCardLifecycle
{
    /** Lepo card status → our card status. */
    private const STATUSES = [
        'ACTIVE'           => Card::STATUS_ACTIVE,
        'PENDING'          => Card::STATUS_PENDING,
        'UNACTIVATED'      => Card::STATUS_PENDING,
        'SHIPMENTPENDING'  => Card::STATUS_PENDING,
        'SHIPPED'          => Card::STATUS_PENDING,
        'FROZEN'           => Card::STATUS_FROZEN,
        'SUSPENDED'        => Card::STATUS_FROZEN,
        'PAYMENT_REQUIRED' => Card::STATUS_PAYMENT_REQUIRED,
        'BLOCKED'          => Card::STATUS_BLOCKED,
        'FAILED'           => Card::STATUS_FAILED,
        'EXPIRED'          => Card::STATUS_EXPIRED,
        'CANCELLED'        => Card::STATUS_CANCELLED,
    ];

    public function __construct(
        private readonly LepoClient $client,
        private readonly LepoCardTransactionParser $transactions,
        private readonly CardPushNotifications $pushes,
    ) {
    }

    /**
     * How long a freeze, unfreeze or close by the owner keeps the matching
     * webhook quiet; it may come before or after the card is read again.
     */
    private const OWNER_CHANGE_SECONDS = 300;

    /**
     * Lepo allows one widget request per card every 15 seconds. Its answer
     * is reused a little longer than that, so the next request after the
     * reuse is allowed again. The token itself lives about five minutes.
     */
    public const WIDGET_REUSE_SECONDS = 16;

    /**
     * The local card row, before Lepo opens the card, of the chosen product
     * (null is the default product).
     */
    public function createPending(Cardholder $cardholder, ?string $productId = null): Card
    {
        // One request at a time per user, so two taps cannot pass the limit.
        return Cache::lock("cards:lepo:create:{$cardholder->user_id}", 10)->block(5, function () use ($cardholder, $productId): Card {
            if (! self::hasRoomFor((int) $cardholder->user_id)) {
                throw CardProviderException::cardLimit();
            }

            return Card::create([
                'user_id'            => $cardholder->user_id,
                'cardholder_id'      => $cardholder->id,
                'funding_account_id' => $cardholder->fundingAccount()->value('id'),
                'issuer'             => 'lepo',
                'product_id'         => $productId ?? LepoCardProduct::defaultId(),
                'status'             => Card::STATUS_PENDING,
                'currency'           => 'USD',
            ]);
        });
    }

    /**
     * Whether the user holds fewer Lepo cards than allowed. Cancelled,
     * expired and failed cards do not count.
     */
    public static function hasRoomFor(int $userId): bool
    {
        $held = Card::query()
            ->where('user_id', $userId)
            ->where('issuer', 'lepo')
            ->whereNotIn('status', Card::CLOSED_STATUSES)
            ->count();

        return $held < max(1, (int) config('cardissuance.providers.lepo_max_cards', 1));
    }

    /**
     * Opens the card at Lepo. Safe to retry: a card Lepo already created for
     * this row (found by our card id) is adopted instead of opening another.
     */
    public function open(Card $card): Card
    {
        if ($card->isOpenAtProvider()) {
            return $card;
        }

        // One open per card at a time, and a card a previous attempt already
        // created at Lepo (found by our card id) is adopted, never created twice.
        return Cache::lock("cards:lepo:open:{$card->id}", 30)->block(10, function () use ($card): Card {
            $card->refresh();

            return $card->isOpenAtProvider() ? $card : $this->createAtLepo($card);
        });
    }

    private function createAtLepo(Card $card): Card
    {
        $cardholder = $this->cardholderOf($card);
        $userId = $this->lepoUserId($cardholder);
        // The card type of the card's own product; a product that is no
        // longer configured never falls back to another card type.
        $cardTypeId = LepoCardProduct::cardTypeIdFor($card->product_id);
        if ($cardTypeId <= 0) {
            throw CardProviderException::providerUnavailable('lepo', 'NO_CARD_TYPE');
        }

        $lepoCard = $this->findByExternalId($userId, $card->id);
        if ($lepoCard !== null) {
            return $this->adopt($card, $lepoCard);
        }

        // Lepo takes the 1 USD issue fee on every create call, even one it
        // refuses (2026-12-03: six fees, no card). So a card is asked for once;
        // after that only an operator decides.
        $earlier = self::createAttempt($card);
        if ($earlier !== null) {
            throw $earlier['outcome'] === 'refused'
                ? CardProviderException::cardOpenRefused(is_string($earlier['code'] ?? null) ? $earlier['code'] : null)
                : CardProviderException::cardOpenUnclear();
        }
        $this->recordCreateAttempt($card, ['outcome' => 'sent']);

        try {
            $lepoCard = $this->client->createCard([
                'userId'         => (int) $userId,
                'cardTypeId'     => $cardTypeId,
                'phone'          => (string) $cardholder->phone,
                'externalCardId' => $card->id,
            ]);
        } catch (LepoApiException $e) {
            $lepoCard = $this->findByExternalId($userId, $card->id);
            if ($lepoCard === null) {
                $refused = $e->isDefiniteRefusal();
                $this->recordCreateAttempt($card, ['outcome' => $refused ? 'refused' : 'unclear', 'code' => $e->lepoCode(), 'http' => $e->httpStatus()]);
                // Lepo's own error text is left out: it can echo personal data.
                Log::warning('Lepo did not open a card', [
                    'card_id' => $card->id, 'product_id' => $card->product_id, 'card_type_id' => $cardTypeId,
                    'http'    => $e->httpStatus(), 'lepo_code' => $e->lepoCode(), 'refused' => $refused,
                ]);

                throw $refused ? CardProviderException::cardOpenRefused($e->lepoCode()) : CardProviderException::cardOpenUnclear();
            }
        }

        return $this->adopt($card, $lepoCard);
    }

    /**
     * The create call already sent to Lepo for this card, if any:
     * outcome sent, refused or unclear, with Lepo's code and HTTP status.
     *
     * @return array<string, mixed>|null
     */
    public static function createAttempt(Card $card): ?array
    {
        $attempt = ($card->metadata ?? [])['lepo_create'] ?? null;

        return is_array($attempt) ? $attempt : null;
    }

    /**
     * @param  array<string, mixed>  $attempt
     */
    private function recordCreateAttempt(Card $card, array $attempt): void
    {
        $card->forceFill(['metadata' => array_merge($card->metadata ?? [], [
            'lepo_create' => $attempt + ['at' => now()->toIso8601String()],
        ])])->save();
    }

    /**
     * @param  array<mixed>  $lepoCard
     */
    private function adopt(Card $card, array $lepoCard): Card
    {
        $id = $lepoCard['id'] ?? null;
        if (! is_scalar($id) || (string) $id === '') {
            throw CardProviderException::providerUnavailable('lepo', 'NO_CARD_ID');
        }

        $card->issuer_card_token = (string) $id;

        return $this->sync($card, $lepoCard);
    }

    /**
     * Copies Lepo's view of the card onto the row and announces a status change.
     *
     * @param  array<mixed>  $lepoCard
     */
    public function sync(Card $card, array $lepoCard): Card
    {
        $before = $card->status;
        $status = self::STATUSES[strtoupper(trim((string) ($lepoCard['status'] ?? '')))] ?? $card->status;

        $card->forceFill([
            'status'        => $status,
            'last4'         => $this->last4($lepoCard['cardNumber'] ?? null) ?? $card->last4,
            'network'       => $this->network($lepoCard['cardNetwork'] ?? null) ?? $card->network,
            'expires_at'    => $this->expiry($lepoCard) ?? $card->expires_at,
            'balance_cents' => $this->cents(is_array($lepoCard['balance'] ?? null) ? ($lepoCard['balance']['available'] ?? null) : null) ?? $card->balance_cents,
            'frozen_at'     => $status === Card::STATUS_FROZEN ? ($card->frozen_at ?? now()) : null,
            'cancelled_at'  => $status === Card::STATUS_CANCELLED ? ($card->cancelled_at ?? now()) : $card->cancelled_at,
        ])->save();

        $this->recordIssuerFreeze($card, strtoupper(trim((string) ($lepoCard['status'] ?? ''))));

        if ($status !== $before) {
            CardStateChanged::dispatch((int) $card->user_id, $card->id, $status, (int) ($card->balance_cents ?? 0));
            $this->pushes->cardStatusChanged($card, (string) $before, (string) $status, Cache::has(self::ownerChangeKey($card)));
        }

        return $card;
    }

    /**
     * A suspension or block by the card issuer is not the owner's freeze, so
     * the owner must not lift it (as for FinCard issuer blocks). It is lifted
     * when Lepo reports the card active again; a support freeze stays.
     */
    private function recordIssuerFreeze(Card $card, string $lepoStatus): void
    {
        if (! $card->isOpenAtProvider()) {
            return;
        }

        $token = (string) $card->issuer_card_token;
        if (in_array($lepoStatus, ['SUSPENDED', 'BLOCKED'], true)) {
            CardStaffFreeze::place($token, null, CardStaffFreeze::SOURCE_ISSUER);
        } elseif ($lepoStatus === 'ACTIVE') {
            CardStaffFreeze::query()->where('issuer_card_token', $token)->where('source', CardStaffFreeze::SOURCE_ISSUER)->delete();
        }
    }

    /**
     * The owner is changing the card in the app (directly, or by closing it
     * after a withdrawal), so the change sends no push.
     */
    private function markOwnerChange(Card $card): void
    {
        Cache::put(self::ownerChangeKey($card), 1, now()->addSeconds(self::OWNER_CHANGE_SECONDS));
    }

    private static function ownerChangeKey(Card $card): string
    {
        return 'cards:lepo:owner-change:' . $card->id;
    }

    public function refresh(Card $card): Card
    {
        return $this->sync($card, $this->live($card));
    }

    public function freeze(Card $card): Card
    {
        $this->markOwnerChange($card);
        $this->call(fn (): array => $this->client->freezeCard($this->token($card), $this->lepoUserId($this->cardholderOf($card))));

        return $this->refresh($card);
    }

    public function unfreeze(Card $card): Card
    {
        $this->markOwnerChange($card);
        $this->call(fn (): array => $this->client->enableCard($this->token($card), $this->lepoUserId($this->cardholderOf($card))));

        return $this->refresh($card);
    }

    /**
     * Cancels the card only after Lepo confirms it holds no money (available,
     * pending and frozen balance). An unreadable balance refuses the cancel.
     */
    public function cancel(Card $card): Card
    {
        $this->markOwnerChange($card);

        return $this->underMoneyLock($card, fn (): Card => $this->cancelUnlocked($card->refresh()));
    }

    /**
     * Never while a top-up moves money for this user, and never while the
     * card has a top-up waiting, moving or unresolved, or a withdrawal
     * between steps: money landing on a deleted card would be lost.
     *
     * @param  callable(): Card  $cancel
     */
    private function underMoneyLock(Card $card, callable $cancel): Card
    {
        $lock = Cache::lock(LepoTopUpPipeline::moneyLockKey((int) $card->user_id), LepoTopUpPipeline::LOCK_SECONDS);
        if (! $lock->get()) {
            throw CardProviderException::providerUnavailable('lepo', 'MONEY_OPERATION_IN_PROGRESS');
        }

        try {
            $busy = CardTopUp::query()
                ->where('card_id', $card->id)
                ->whereIn('status', [...CardTopUp::OPEN, CardTopUp::STATUS_NEEDS_ATTENTION])
                ->exists();
            if ($busy) {
                throw CardProviderException::topUp('topup_in_progress');
            }

            // Nor while money from this card is between steps of a withdrawal.
            $withdrawing = CardWithdrawal::query()
                ->where('card_id', $card->id)
                ->whereIn('status', CardWithdrawal::ACTIVE)
                ->exists();
            if ($withdrawing) {
                throw CardProviderException::withdrawalInProgress();
            }

            return $cancel();
        } finally {
            $lock->release();
        }
    }

    private function cancelUnlocked(Card $card): Card
    {
        $live = $this->live($card);
        $balance = $live['balance'] ?? null;
        if (! is_array($balance)) {
            throw CardProviderException::providerUnavailable('lepo', 'NO_BALANCE');
        }

        // Every part must be present and readable: a missing part is not zero,
        // and Lepo deletes a cancelled card permanently.
        $total = '0';
        foreach (['available', 'pending', 'frozen'] as $part) {
            $amount = $balance[$part] ?? null;
            if ((! is_string($amount) && ! is_int($amount)) || ! is_numeric(trim((string) $amount))) {
                throw CardProviderException::providerUnavailable('lepo', 'NO_BALANCE');
            }
            $total = bcadd($total, bcadd(trim((string) $amount), '0', 6), 6);
        }

        if (bccomp($total, '0', 6) === 1) {
            $this->sync($card, $live);

            throw CardProviderException::holdsMoney();
        }

        $this->call(fn (): array => $this->client->deleteCard($this->token($card), $this->lepoUserId($this->cardholderOf($card))));

        // Lepo deletes the card permanently, so it may no longer be readable.
        return $this->sync($card, ['status' => 'CANCELLED'] + $live);
    }

    /**
     * Cancels a row Lepo has not opened as far as we know. An open attempt
     * may still have created the card at Lepo, so Lepo is asked first: a card
     * found by our card id goes through the guarded cancel above, and when
     * Lepo cannot be asked the row stays as it is.
     */
    public function cancelUnopened(Card $card): Card
    {
        $this->markOwnerChange($card);

        return $this->underMoneyLock($card, function () use ($card): Card {
            $card->refresh();
            if ($card->isOpenAtProvider()) {
                return $this->cancelUnlocked($card);
            }

            $userId = $this->lepoUserId($this->cardholderOf($card));
            $cards = $this->call(fn (): array => $this->client->listCards($userId))['cards'] ?? [];
            foreach (is_array($cards) ? $cards : [] as $lepoCard) {
                if (is_array($lepoCard) && ($lepoCard['externalCardId'] ?? null) === $card->id) {
                    return $this->cancelUnlocked($this->adopt($card, $lepoCard));
                }
            }

            return $this->sync($card, ['status' => 'CANCELLED']);
        });
    }

    /**
     * One page of card transactions in the shape LepoCardTransactionParser
     * gives (the same shape as the card.transaction webhook). Pages count
     * from 0, as Lepo documents them ("starting from 0, default: 0").
     *
     * @return array{items: list<array{id: string, type: string, direction: string, amount: string, currency: string, fee: string, status: string, merchant: ?string, merchant_country: ?string, occurred_at: ?string, provider_type: ?string, related_id: ?string, local_amount: ?string, local_currency: ?string, decline_reason: ?string, decline_code: ?string}>, has_more: bool, total: int|null}
     */
    public function transactions(Card $card, int $page, int $limit): array
    {
        $response = $this->call(fn (): array => $this->client->getCardTransactions($this->token($card), $this->lepoUserId($this->cardholderOf($card)), max(0, $page), max(1, min(50, $limit))));

        $items = [];
        foreach (is_array($response['transactions'] ?? null) ? $response['transactions'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $items[] = $this->transactions->parse($row);
        }

        $total = $response['total'] ?? null;

        return ['items' => $items, 'has_more' => ($response['hasMorePages'] ?? false) === true, 'total' => is_numeric($total) ? (int) $total : null];
    }

    /**
     * A short-lived Interlace Widget.js token for the card-details page, and
     * Lepo's own hosted page that shows the card with it (`widgetUrl`). Lepo's
     * page runs on Lepo's own host; Widget.js on our own page got no card
     * data from Interlace (2026-12-03 and 12-04). The page is kept only when
     * it is on an allowed https host.
     *
     * Lepo allows one widget request per card every 15 seconds and answers
     * 429 to the next one. The answer is kept encrypted in the cache for at
     * most WIDGET_REUSE_SECONDS, for this card and its owner, so opening the
     * details twice in a row asks Lepo once. A 429 is the `provider_busy`
     * reason: the owner is asked to wait a few seconds.
     *
     * @return array{token: string, expires_in: int, page_url: string|null}
     */
    public function widgetToken(Card $card): array
    {
        $kept = $this->keptWidget($card);
        if ($kept !== null) {
            return $kept;
        }

        try {
            $response = $this->client->getCardWidget($this->token($card), $this->lepoUserId($this->cardholderOf($card)));
        } catch (LepoApiException $e) {
            throw $e->httpStatus() === 429 ? CardProviderException::providerBusy('lepo') : CardProviderException::providerUnavailable('lepo', $e->lepoCode());
        }

        $token = $response['widgetToken'] ?? null;
        if (! is_string($token) || $token === '') {
            throw CardProviderException::providerUnavailable('lepo', 'NO_WIDGET_TOKEN');
        }

        $expiresIn = $response['expiresIn'] ?? 300;
        $widget = ['token' => $token, 'expires_in' => is_numeric($expiresIn) ? (int) $expiresIn : 300, 'page_url' => self::widgetPageUrl($response['widgetUrl'] ?? null)];
        $this->keepWidget($card, $widget);

        return $widget;
    }

    public static function widgetCacheKey(Card $card): string
    {
        return "cards:lepo:widget:{$card->id}:{$card->user_id}";
    }

    /**
     * @param  array{token: string, expires_in: int, page_url: string|null}  $widget
     */
    private function keepWidget(Card $card, array $widget): void
    {
        // Never longer than the token itself lives.
        $seconds = min(self::WIDGET_REUSE_SECONDS, $widget['expires_in'] - 1);
        if ($seconds <= 0) {
            return;
        }

        $entry = ['token' => $widget['token'], 'expires_at' => now()->addSeconds($widget['expires_in'])->getTimestamp(), 'page_url' => $widget['page_url']];
        Cache::put(self::widgetCacheKey($card), Crypt::encryptString((string) json_encode($entry)), $seconds);
    }

    /**
     * @return array{token: string, expires_in: int, page_url: string|null}|null
     */
    private function keptWidget(Card $card): ?array
    {
        $raw = Cache::get(self::widgetCacheKey($card));
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $entry = json_decode(Crypt::decryptString($raw), true);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($entry) || ! is_string($entry['token'] ?? null) || ! is_int($entry['expires_at'] ?? null)) {
            return null;
        }

        $left = $entry['expires_at'] - now()->getTimestamp();
        if ($left <= 0) {
            return null;
        }

        return ['token' => $entry['token'], 'expires_in' => $left, 'page_url' => is_string($entry['page_url'] ?? null) ? $entry['page_url'] : null];
    }

    /**
     * The hosted card page, only on an https host from
     * cardissuance.issuers.lepo.widget_page_hosts (no user info, no port).
     */
    private static function widgetPageUrl(mixed $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }

        $parts = parse_url($url);
        $allowed = array_filter(array_map('trim', explode(',', strtolower((string) config('cardissuance.issuers.lepo.widget_page_hosts', '')))));
        if (! is_array($parts)) {
            return null;
        }
        $plainHttps = ($parts['scheme'] ?? '') === 'https' && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port']);
        $allowedHost = in_array(strtolower($parts['host'] ?? ''), $allowed, true);
        if (! $plainHttps || ! $allowedHost) {
            return null;
        }

        return $url;
    }

    /**
     * @return array<mixed>
     */
    private function live(Card $card): array
    {
        return $this->call(fn (): array => $this->client->getCard($this->token($card), $this->lepoUserId($this->cardholderOf($card))));
    }

    /**
     * @return array<mixed>|null
     */
    private function findByExternalId(string $userId, string $cardId): ?array
    {
        try {
            $cards = $this->client->listCards($userId)['cards'] ?? [];
        } catch (LepoApiException) {
            return null;
        }

        foreach (is_array($cards) ? $cards : [] as $lepoCard) {
            if (is_array($lepoCard) && ($lepoCard['externalCardId'] ?? null) === $cardId) {
                return $lepoCard;
            }
        }

        return null;
    }

    private function cardholderOf(Card $card): Cardholder
    {
        return $card->cardholder()->first() ?? throw CardProviderException::providerUnavailable('lepo', 'NO_CARDHOLDER');
    }

    private function lepoUserId(Cardholder $cardholder): string
    {
        $id = (string) $cardholder->issuer_cardholder_id;
        if ($id === '') {
            throw CardProviderException::providerUnavailable('lepo', 'NO_USER_ID');
        }

        return $id;
    }

    private function token(Card $card): string
    {
        if (! $card->isOpenAtProvider()) {
            throw CardProviderException::providerUnavailable('lepo', 'CARD_NOT_OPEN');
        }

        return (string) $card->issuer_card_token;
    }

    private function last4(mixed $cardNumber): ?string
    {
        return is_string($cardNumber) && preg_match('/(\d{4})\D*$/', $cardNumber, $m) === 1 ? $m[1] : null;
    }

    private function network(mixed $network): ?string
    {
        $value = is_string($network) ? strtolower(trim($network)) : '';

        return $value !== '' ? $value : null;
    }

    /**
     * The card's expiry: Lepo's expMonth/expYear when given, else expiryDate
     * in a format we know (MM/YY, MM/YYYY or YYYY-MM-DD). A card expires at
     * the end of its month. Anything else is ignored rather than guessed.
     *
     * @param  array<mixed>  $lepoCard
     */
    private function expiry(array $lepoCard): ?Carbon
    {
        $month = $lepoCard['expMonth'] ?? null;
        $year = $lepoCard['expYear'] ?? null;
        if (is_scalar($month) && is_scalar($year) && preg_match('/^\d{1,2}$/', (string) $month) === 1 && preg_match('/^\d{4}$/', (string) $year) === 1) {
            return $this->endOfMonth((int) $year, (int) $month);
        }

        $date = is_string($lepoCard['expiryDate'] ?? null) ? trim($lepoCard['expiryDate']) : '';
        if (preg_match('#^(\d{1,2})/(\d{2}|\d{4})$#', $date, $m) === 1) {
            return $this->endOfMonth(strlen($m[2]) === 2 ? 2000 + (int) $m[2] : (int) $m[2], (int) $m[1]);
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $date) === 1) {
            try {
                return Carbon::parse(substr($date, 0, 10))->endOfDay();
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function endOfMonth(int $year, int $month): ?Carbon
    {
        return $month >= 1 && $month <= 12 ? Carbon::create($year, $month, 1)?->endOfMonth() : null;
    }

    /**
     * "12.345" → 1234 (whole cents, rounded down).
     */
    private function cents(mixed $amount): ?int
    {
        if (! is_string($amount) && ! is_int($amount)) {
            return null;
        }

        $value = trim((string) $amount);
        if (! is_numeric($value)) {
            return null;
        }

        return (int) bcmul(bcadd($value, '0', 6), '100', 0);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function call(callable $call): mixed
    {
        try {
            return $call();
        } catch (LepoApiException $e) {
            throw CardProviderException::providerUnavailable('lepo', $e->lepoCode());
        }
    }
}
