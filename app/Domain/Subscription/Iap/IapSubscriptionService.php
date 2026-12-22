<?php

/**
 * IapSubscriptionService — Plan B Slice 2 IAP path.
 *
 * Owns the custom (non-Cashier) Apple App Store + Google Play subscription
 * flow per Backend-Q1 γ. Separate from the Stripe-only SubscriptionService —
 * the two paths are deliberately isolated so neither becomes a god-service.
 *
 * Endpoints powered: POST /api/v1/subscription/iap/verify
 *
 * Returns the same `['code' => ...]` / `['success' => ...]` shape as
 * SubscriptionService so the controller can render uniformly via
 * ErrorResponse::make().
 *
 * @see docs/superpowers/specs/2026-05-10-slice-2-iap-design.md §5.1 / §5.7
 */

declare(strict_types=1);

namespace App\Domain\Subscription\Iap;

use App\Domain\Subscription\Events\SubscriptionTierChanged;
use App\Domain\Subscription\Models\IapReceipt;
use App\Domain\Subscription\Models\IapSubscription;
use App\Domain\Subscription\Models\IapSubscriptionEvent;
use App\Domain\Subscription\Models\RevenueOutboxEvent;
use App\Domain\Subscription\Models\SubscriptionConsentLog;
use App\Domain\Subscription\Projections\SubscriptionProjection;
use App\Domain\Subscription\Services\ConsentLogWriter;
use App\Domain\Subscription\Services\SubscriptionService;
use App\Infrastructure\Database\Savepoint;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class IapSubscriptionService
{
    /**
     * The verify result code when the store could not be asked (HTTP 503).
     */
    public const STORE_UNAVAILABLE = 'SERVICE_UNAVAILABLE';

    private const TERMINAL_STATUSES = [
        IapSubscription::STATUS_EXPIRED,
        IapSubscription::STATUS_REFUNDED,
        IapSubscription::STATUS_CANCELLED,
    ];

    public function __construct(
        private readonly AppleReceiptVerifier $apple,
        private readonly GooglePlayReceiptVerifier $google,
        private readonly SubscriptionProjection $projection,
        private readonly SubscriptionService $subscriptionService,
        private readonly ConsentLogWriter $consent,
        private readonly IapPlanResolver $plans,
    ) {
    }

    /**
     * POST /api/v1/subscription/iap/verify — implements the §5.1 processing
     * sequence end to end. On success returns `success` = {data: record,
     * meta: {reactivated}} where the record is the stored subscription in the
     * app's shape; otherwise an error code envelope. A success always means
     * the subscription row is stored: the app finishes the store transaction
     * only on a 2xx, so anything else must be an error the store redelivers.
     *
     * The plan comes from the verified receipt (Apple product id, Google
     * product id and base plan), never from the request. A productId in the
     * request is optional; when sent it must match the receipt.
     *
     * @param array{
     *     platform: string,
     *     receipt: string,
     *     originalTransactionId?: string|null,
     *     productId?: string|null,
     *     appVersion?: string|null,
     *     currency?: string|null,
     *     withdrawalConsent?: array{
     *         given: bool, shownAt: string, acceptedAt: string,
     *         consentText: string, version: int
     *     }|null
     * } $input
     *
     * @return array{code?: string, noStore?: bool, context?: array<string, mixed>, success?: array<string, mixed>}
     */
    public function verify(User $user, array $input, ?string $remoteIp = null, ?string $userAgent = null): array
    {
        $platform = $input['platform'];
        $claimedProductId = isset($input['productId']) && $input['productId'] !== '' ? (string) $input['productId'] : null;

        // 1. Verify the receipt with the store.
        try {
            if ($platform === 'apple_iap') {
                $verified = $this->apple->verify(
                    (string) $input['receipt'],
                    (string) ($input['originalTransactionId'] ?? ''),
                );
            } else {
                $verified = $this->google->verify((string) $input['receipt'], $claimedProductId);
            }
        } catch (IapStoreUnavailableException $e) {
            // The store could not be asked: not an answer about the
            // purchase. 503 is never stored, so the app's retry runs again.
            Log::warning('iap.verify.store_unavailable', [
                'platform' => $platform,
                'reason'   => $e->getMessage(),
                'user_id'  => $user->id,
            ]);

            return ['code' => self::STORE_UNAVAILABLE];
        } catch (IapVerificationException $e) {
            Log::info('iap.verify.receipt_rejected', [
                'platform' => $platform,
                'reason'   => $e->getMessage(),
                'user_id'  => $user->id,
            ]);

            return ['code' => 'ERR_SUB_001'];
        }

        // 2. A product the client names must be the one the store verified.
        if ($claimedProductId !== null && $claimedProductId !== $verified->productId) {
            Log::warning('iap.verify.product_mismatch', [
                'platform' => $platform,
                'user_id'  => $user->id,
            ]);

            return [
                'code'    => 'ERR_SUB_001',
                'context' => ['detail' => 'The productId does not match the purchase.'],
            ];
        }

        // 3. The plan, from what the store verified.
        $plan = $verified instanceof AppleVerifiedTransaction
            ? $this->plans->forApple($verified->productId)
            : $this->plans->forGoogle($verified->productId, $verified->basePlanId);
        if ($plan === null) {
            return [
                'code'    => 'ERR_SUB_001',
                'context' => ['detail' => 'The purchase is not a Zelta Pro plan.'],
            ];
        }

        // 4. Family Sharing rejection (Apple only — Google has no equivalent).
        // Emitted as ERR_SUB_002 + kind=family_sharing_unsupported per mobile
        // contract (subscriptionConflict.ts:14 enum). Existing-subscription
        // payload is derived from the receipt itself because there's no row
        // on file yet — mobile hard-requires a non-null existingSubscription
        // object (subscriptionConflict.ts:21–25).
        if ($verified instanceof AppleVerifiedTransaction && $verified->isFamilyShared) {
            return [
                'code'    => 'ERR_SUB_002',
                'context' => [
                    'conflict' => [
                        'kind'                 => 'family_sharing_unsupported',
                        'attemptedSource'      => $platform,
                        'existingSubscription' => $this->existingSubscriptionFromVerified($verified, $platform),
                    ],
                ],
            ];
        }

        // 5. appAccountToken / obfuscatedAccountId binding check.
        // Receipt's account token doesn't match the authenticated user — the
        // transaction was bound to someone else's account. Mobile maps this
        // to kind=different_zelta_user.
        if (! $this->matchesAuthenticatedUser($verified, $user)) {
            return [
                'code'    => 'ERR_SUB_002',
                'context' => [
                    'conflict' => [
                        'kind'                 => 'different_zelta_user',
                        'attemptedSource'      => $platform,
                        'existingSubscription' => $this->existingSubscriptionFromVerified($verified, $platform),
                    ],
                ],
            ];
        }

        // 6-7. The multi-store gate, then persist + outbox + consent in one
        // transaction. Two verifies of one purchase can race past the gate
        // and both insert; the loser hits a unique index. The other
        // request's row is committed by then, so one more pass finds it and
        // answers like any repeat (200 with the stored record). Only a live
        // subscription from the other store or Stripe is a conflict.
        $attempt = 0;
        while (true) {
            $attempt++;
            if ($this->otherSourceActive($user, $platform)) {
                return $this->twoStoresActive($user, $platform);
            }

            try {
                /** @var array{code?: string, context?: array<string, mixed>, success?: array<string, mixed>} $result */
                $result = DB::transaction(function () use (
                    $verified,
                    $user,
                    $plan,
                    $input,
                    $remoteIp,
                    $userAgent
                ) {
                    if ($verified instanceof AppleVerifiedTransaction) {
                        return $this->persistApple($verified, $user, $plan, $input, $remoteIp, $userAgent);
                    }

                    return $this->persistGoogle($verified, $user, $plan, $input, $remoteIp, $userAgent);
                });

                if (isset($result['success'])) {
                    // The fee tier cache and the Bridge developer fee follow.
                    Event::dispatch(new SubscriptionTierChanged(userId: (int) $user->id, source: 'iap.verify'));
                }

                return $result;
            } catch (QueryException $e) {
                if (! $this->isDuplicateKeyError($e)) {
                    throw $e;
                }

                Log::warning('iap.verify.duplicate_insert_race', [
                    'user_id'  => $user->id,
                    'platform' => $platform,
                    'attempt'  => $attempt,
                    'error'    => $e->getMessage(),
                ]);

                if ($attempt >= 2) {
                    // Still refused: another live row of this user that is
                    // not this purchase. Nothing was stored, so no 2xx.
                    return $this->twoStoresActive($user->refresh(), $platform);
                }

                $user->refresh();
            }
        }
    }

    /**
     * A live Stripe subscription, or a live subscription in the other store.
     */
    private function otherSourceActive(User $user, string $platform): bool
    {
        $opposingStore = $platform === 'apple_iap' ? 'google' : 'apple';

        return $this->projection->hasActiveProSubscription($user, source: 'stripe')
            || $this->projection->hasActiveProSubscription($user, source: $opposingStore);
    }

    /**
     * The Google subscription row a verified purchase belongs to: the row
     * holding this purchase token, else the row holding the token it links to
     * (a plan switch or resubscribe gets a new token whose linkedPurchaseToken
     * names the old one), else the row with the same chain id. Locks the row
     * for the enclosing transaction.
     *
     * With a user (the verify path): a purchase that links to a token we
     * never saw (plan changes A -> B -> C, and only C is verified) falls back
     * to that user's live Google row for the same subscription product,
     * when the store account ids do not differ.
     */
    public function findGoogleChain(GoogleVerifiedSubscription $verified, ?User $user = null): ?IapSubscription
    {
        $hashes = [$this->googleTokenHash($verified->purchaseToken)];
        if ($verified->linkedPurchaseToken !== null && $verified->linkedPurchaseToken !== '') {
            $hashes[] = $this->googleTokenHash($verified->linkedPurchaseToken);
        }

        foreach ($hashes as $hash) {
            /** @var IapSubscription|null $row */
            $row = IapSubscription::query()
                ->where('store', IapSubscription::STORE_GOOGLE)
                ->where('google_purchase_token_hash', $hash)
                ->lockForUpdate()
                ->first();
            if ($row !== null) {
                return $row;
            }
        }

        /** @var IapSubscription|null $row */
        $row = IapSubscription::query()
            ->where('store', IapSubscription::STORE_GOOGLE)
            ->where('play_subscription_resource_id', $verified->subscriptionResourceId)
            ->lockForUpdate()
            ->first();
        if ($row !== null || $user === null || $verified->linkedPurchaseToken === null || $verified->linkedPurchaseToken === '') {
            return $row;
        }

        return $this->liveGoogleRowOfUser($verified, $user);
    }

    /**
     * The user's live Google row of the same subscription product, unless
     * both sides carry a store account id and they differ.
     */
    private function liveGoogleRowOfUser(GoogleVerifiedSubscription $verified, User $user): ?IapSubscription
    {
        $rows = IapSubscription::query()
            ->where('store', IapSubscription::STORE_GOOGLE)
            ->where('user_id', $user->id)
            ->whereIn('status', IapSubscription::ALIVE_STATUSES)
            ->orderByDesc('current_period_ends_at')
            ->lockForUpdate()
            ->get();

        foreach ($rows as $row) {
            $stored = (string) $row->google_obfuscated_account_id;
            $verifiedAccount = (string) $verified->obfuscatedAccountId;
            if ($stored !== '' && $verifiedAccount !== '' && ! hash_equals($stored, $verifiedAccount)) {
                continue;
            }

            $productId = IapReceipt::query()
                ->where('iap_subscription_id', $row->id)
                ->orderByDesc('id')
                ->value('product_id');
            if ($productId !== null && (string) $productId !== $verified->productId) {
                continue;
            }

            Log::info('iap.google.chain_skipped_token', ['subscription_id' => $row->id]);

            return $row;
        }

        return null;
    }

    public function googleTokenHash(string $purchaseToken): string
    {
        return hash_hmac('sha256', $purchaseToken, (string) config('subscription.iap.receipt_pepper', ''));
    }

    /**
     * The plan of a verified Google purchase, or null when it is not a plan
     * we sell.
     */
    public function planForGoogle(GoogleVerifiedSubscription $verified): ?string
    {
        return $this->plans->forGoogle($verified->productId, $verified->basePlanId);
    }

    /**
     * @return array{code: string, noStore: bool, context: array<string, mixed>}
     */
    private function twoStoresActive(User $user, string $platform): array
    {
        $record = $this->projection->record($user);

        // Not kept by the idempotency layer: the answer changes once the
        // user ends the other subscription.
        return [
            'code'    => 'ERR_SUB_002',
            'noStore' => true,
            'context' => [
                'conflict' => [
                    'kind'                 => 'two_stores_active',
                    'attemptedSource'      => $platform,
                    'existingSubscription' => [
                        'source'              => $record['source'] ?? null,
                        'currentPeriodEndsAt' => $record['current_period_ends_at'] ?? null,
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(IapSubscription $subscription, bool $reactivated): array
    {
        return [
            'data' => $this->projection->recordForIap($subscription->refresh()),
            'meta' => ['reactivated' => $reactivated],
        ];
    }

    /**
     * Write a revenue outbox row with an IAP source_type.
     *
     * @param array<string, mixed> $payload
     */
    public function enqueueRevenueOutbox(
        string $store,
        string $notificationId,
        string $eventKind,
        array $payload,
    ): RevenueOutboxEvent {
        $sourceType = $store === 'apple'
            ? RevenueOutboxEvent::SOURCE_APPLE_IAP
            : RevenueOutboxEvent::SOURCE_GOOGLE_PLAY;

        return $this->subscriptionService->enqueueRevenueOutbox(
            sourceType: $sourceType,
            eventId: $notificationId,
            eventKind: $eventKind,
            payload: $payload,
        );
    }

    // ──────────────────────────────────────────────────────────────────────
    // Apple persistence
    // ──────────────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $input
     *
     * @return array{code?: string, context?: array<string, mixed>, success?: array<string, mixed>}
     */
    private function persistApple(
        AppleVerifiedTransaction $verified,
        User $user,
        string $plan,
        array $input,
        ?string $remoteIp,
        ?string $userAgent,
    ): array {
        // 1. Look up existing row by originalTransactionId (stable across
        // renewals and plan switches inside the subscription group).
        /** @var IapSubscription|null $existing */
        $existing = IapSubscription::query()
            ->where('original_transaction_id', $verified->originalTransactionId)
            ->lockForUpdate()
            ->first();

        $isResubscribe = false;
        $revoked = $verified->revocationDate !== null;

        if ($existing === null && ($revoked || $verified->expiresDate?->isFuture() !== true)) {
            // Refunded or revoked by Apple, or already ended: it gives nothing.
            return [
                'code'    => 'ERR_SUB_002',
                'context' => [
                    'conflict' => [
                        'kind'                 => 'stale_receipt',
                        'attemptedSource'      => 'apple_iap',
                        'existingSubscription' => $this->existingSubscriptionFromVerified($verified, 'apple_iap'),
                    ],
                ],
            ];
        }

        if ($existing !== null) {
            // Same Apple sub belonging to a different Zelta user → conflict.
            if ((int) $existing->user_id !== (int) $user->id) {
                return $this->rowConflict('different_zelta_user', 'apple_iap', $existing, $verified->expiresDate);
            }

            $isTerminal = in_array($existing->status, self::TERMINAL_STATUSES, true);
            $expiryFuture = $verified->expiresDate?->isFuture() === true;
            $sameTransaction = $this->lastAppleTransactionId($existing) === $verified->transactionId;
            // Newer than what we hold: another transaction, bought later.
            $isNewer = ! $sameTransaction
                && $verified->purchaseDate !== null
                && ($existing->current_period_starts_at === null
                    || $verified->purchaseDate->gt($existing->current_period_starts_at));

            // Refunded, revoked, ended: only a newer live purchase brings
            // the subscription back. A repeat of the transaction that ended
            // never does.
            if ($revoked || ($isTerminal && (! $expiryFuture || ! $isNewer))) {
                return $this->rowConflict('stale_receipt', 'apple_iap', $existing, $verified->expiresDate);
            }

            // A transaction we already have: the store notifications may
            // have moved the row on since, so nothing changes.
            if ($sameTransaction) {
                return ['success' => $this->answer($existing, false)];
            }

            // A newer transaction (a renewal, a plan switch, a resubscribe)
            // brings the row up to date. The renewal setting
            // (cancel_at_period_end) is only ever changed by Apple's
            // DID_CHANGE_RENEWAL_STATUS notification.
            if ($isNewer && $this->isAtLeastAsNew($verified->expiresDate, $existing->current_period_ends_at)) {
                $existing->plan = $plan;
                $existing->current_period_ends_at = $verified->expiresDate;
                $existing->current_period_starts_at = $verified->purchaseDate;
                if ($expiryFuture && $existing->status !== IapSubscription::STATUS_PAUSED) {
                    $existing->status = $verified->isTrialPeriod
                        ? IapSubscription::STATUS_TRIALING
                        : IapSubscription::STATUS_ACTIVE;
                }
                // A paid purchase after the subscription had ended.
                $isResubscribe = $isTerminal;
            }

            if (! $existing->isDirty()) {
                return ['success' => $this->answer($existing, false)];
            }

            $existing->last_notification_type = 'verify';
            $existing->save();
            $subscription = $existing;
            $isNew = false;
        } else {
            $subscription = new IapSubscription([
                'id'      => (string) Str::uuid(),
                'user_id' => $user->id,
                'store'   => IapSubscription::STORE_APPLE,
                'tier'    => 'pro',
                'plan'    => $plan,
                'status'  => $verified->isTrialPeriod
                    ? IapSubscription::STATUS_TRIALING
                    : IapSubscription::STATUS_ACTIVE,
                'original_transaction_id'  => $verified->originalTransactionId,
                'apple_app_account_token'  => $verified->appAccountToken,
                'trial_started_at'         => $verified->isTrialPeriod ? $verified->purchaseDate : null,
                'trial_ends_at'            => $verified->isTrialPeriod ? $verified->expiresDate : null,
                'current_period_starts_at' => $verified->purchaseDate,
                'current_period_ends_at'   => $verified->expiresDate,
                'cancel_at_period_end'     => false,
                'last_notification_type'   => 'verify',
            ]);
            $subscription->save();
            $isNew = true;
        }

        $this->appendEvent(
            aggregate: $subscription,
            eventClass: match (true) {
                $isNew         => 'AppleSubscriptionVerified',
                $isResubscribe => 'AppleSubscriptionReactivated',
                default        => 'AppleSubscriptionUpdated',
            },
            payload: [
                'productId'             => $verified->productId,
                'plan'                  => $plan,
                'originalTransactionId' => $verified->originalTransactionId,
                'transactionId'         => $verified->transactionId,
                'isTrialPeriod'         => $verified->isTrialPeriod,
                'isSandbox'             => $verified->isSandbox,
            ],
        );

        $this->writeReceipt(
            subscription: $subscription,
            store: IapSubscription::STORE_APPLE,
            verified: $verified,
            user: $user,
        );

        $this->writeConsentLogIfPresent($user, $subscription, $input, $remoteIp, $userAgent);

        // Income: the first purchase and a paid resubscribe, keyed on the
        // transaction so the store notification for the same transaction
        // adds nothing. A renewal or a plan switch seen here is recorded by
        // its notification instead.
        if ($isNew || $isResubscribe) {
            $this->enqueueRevenueOutbox(
                store: IapSubscription::STORE_APPLE,
                notificationId: self::appleTransactionEventId($verified->transactionId),
                eventKind: $isResubscribe ? 'iap_subscription_resubscribed' : 'iap_subscription_initial',
                payload: [
                    'userId'       => $user->id,
                    'aggregateId'  => $subscription->id,
                    'amount'       => $verified->amountSmallestUnit,
                    'decimals'     => $verified->amountDecimals,
                    'denomination' => $verified->amountCurrency,
                    'plan'         => $plan,
                    'productId'    => $verified->productId,
                    'emittedAt'    => now()->toIso8601String(),
                    'rawType'      => 'apple_iap_verify',
                ],
            );
        }

        return ['success' => $this->answer($subscription, $isResubscribe)];
    }

    // ──────────────────────────────────────────────────────────────────────
    // Google persistence
    // ──────────────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $input
     *
     * @return array{code?: string, context?: array<string, mixed>, success?: array<string, mixed>}
     */
    private function persistGoogle(
        GoogleVerifiedSubscription $verified,
        User $user,
        string $plan,
        array $input,
        ?string $remoteIp,
        ?string $userAgent,
    ): array {
        $purchaseTokenHash = $this->googleTokenHash($verified->purchaseToken);
        $status = self::googleStatus($verified);
        $expiryFuture = $verified->expiryTime?->isFuture() === true;

        $existing = $this->findGoogleChain($verified, $user);

        if ($existing !== null && (int) $existing->user_id !== (int) $user->id) {
            return $this->rowConflict('different_zelta_user', 'google_play', $existing, $verified->expiryTime);
        }

        // Google says the purchase has ended: nothing to give.
        if (! in_array($status, IapSubscription::ALIVE_STATUSES, true) || ! $expiryFuture) {
            if ($existing !== null) {
                return $this->rowConflict('stale_receipt', 'google_play', $existing, $verified->expiryTime);
            }

            return [
                'code'    => 'ERR_SUB_002',
                'context' => [
                    'conflict' => [
                        'kind'                 => 'stale_receipt',
                        'attemptedSource'      => 'google_play',
                        'existingSubscription' => $this->existingSubscriptionFromVerified($verified, 'google_play'),
                    ],
                ],
            ];
        }

        $isResubscribe = false;
        $isNewToken = true;

        if ($existing !== null) {
            $isNewToken = $existing->google_purchase_token_hash !== $purchaseTokenHash;
            $wasEnded = in_array($existing->status, self::TERMINAL_STATUSES, true);
            $isResubscribe = $wasEnded || ($existing->cancel_at_period_end && ! self::googleCancelled($verified));

            // The purchase Google verified is the current state of the chain
            // when it is the newest token or ends no earlier than what we hold.
            if ($isNewToken || $this->isAtLeastAsNew($verified->expiryTime, $existing->current_period_ends_at)) {
                $existing->fill([
                    'plan'                       => $plan,
                    'status'                     => $status,
                    'google_purchase_token_hash' => $purchaseTokenHash,
                    'current_period_starts_at'   => $verified->startTime ?? $existing->current_period_starts_at,
                    'current_period_ends_at'     => $verified->expiryTime,
                    'cancel_at_period_end'       => self::googleCancelled($verified),
                ]);
            }

            if (! $existing->isDirty()) {
                return ['success' => $this->answer($existing, false)];
            }

            $existing->last_notification_type = 'verify';
            $existing->save();
            $subscription = $existing;
            $isNew = false;
        } else {
            $subscription = new IapSubscription([
                'id'                            => (string) Str::uuid(),
                'user_id'                       => $user->id,
                'store'                         => IapSubscription::STORE_GOOGLE,
                'tier'                          => 'pro',
                'plan'                          => $plan,
                'status'                        => $status,
                'play_subscription_resource_id' => $verified->subscriptionResourceId,
                'google_purchase_token_hash'    => $purchaseTokenHash,
                'google_obfuscated_account_id'  => $verified->obfuscatedAccountId,
                'trial_started_at'              => $verified->isTrialPeriod ? $verified->startTime : null,
                'trial_ends_at'                 => $verified->isTrialPeriod ? $verified->expiryTime : null,
                'current_period_starts_at'      => $verified->startTime,
                'current_period_ends_at'        => $verified->expiryTime,
                'cancel_at_period_end'          => self::googleCancelled($verified),
                'last_notification_type'        => 'verify',
            ]);
            $subscription->save();
            $isNew = true;
        }

        $this->appendEvent(
            aggregate: $subscription,
            eventClass: match (true) {
                $isNew         => 'GoogleSubscriptionVerified',
                $isResubscribe => 'GoogleSubscriptionReactivated',
                default        => 'GoogleSubscriptionUpdated',
            },
            payload: [
                'productId'              => $verified->productId,
                'basePlanId'             => $verified->basePlanId,
                'plan'                   => $plan,
                'subscriptionResourceId' => $verified->subscriptionResourceId,
                'state'                  => $verified->state,
                'isTrialPeriod'          => $verified->isTrialPeriod,
            ],
        );

        $this->writeReceipt(
            subscription: $subscription,
            store: IapSubscription::STORE_GOOGLE,
            verified: $verified,
            user: $user,
        );

        $this->writeConsentLogIfPresent($user, $subscription, $input, $remoteIp, $userAgent);

        // Income: once per purchase token (a new chain, a plan switch or a
        // resubscribe gets a new token). The store notification for the same
        // token uses the same key, so it is never counted twice.
        if ($isNewToken) {
            $this->enqueueRevenueOutbox(
                store: IapSubscription::STORE_GOOGLE,
                notificationId: self::googlePurchaseEventId($verified->purchaseToken),
                eventKind: 'iap_subscription_initial',
                payload: [
                    'userId'       => $user->id,
                    'aggregateId'  => $subscription->id,
                    'amount'       => $verified->amountSmallestUnit,
                    'decimals'     => $verified->amountDecimals,
                    'denomination' => $verified->amountCurrency,
                    'plan'         => $plan,
                    'productId'    => $verified->productId,
                    'emittedAt'    => now()->toIso8601String(),
                    'rawType'      => 'google_play_verify',
                ],
            );
        }

        return ['success' => $this->answer($subscription, $isResubscribe)];
    }

    /**
     * The revenue outbox key of a Google purchase token, shared by /verify
     * and the SUBSCRIPTION_PURCHASED notification.
     */
    public static function googlePurchaseEventId(string $purchaseToken): string
    {
        return 'verify:' . hash('sha256', $purchaseToken);
    }

    /**
     * The revenue outbox key of a paid Apple transaction (a first purchase,
     * a resubscribe, an upgrade), shared by /verify and the store
     * notifications, so each transaction is income once.
     */
    public static function appleTransactionEventId(string $transactionId): string
    {
        return 'apple:tx:' . $transactionId;
    }

    /**
     * Our status for a verified Google purchase (subscriptionsv2 state).
     */
    public static function googleStatus(GoogleVerifiedSubscription $verified): string
    {
        if ($verified->isTrialPeriod) {
            return IapSubscription::STATUS_TRIALING;
        }

        return match ($verified->state) {
            'SUBSCRIPTION_STATE_ACTIVE',
            'SUBSCRIPTION_STATE_CANCELED'        => IapSubscription::STATUS_ACTIVE,
            'SUBSCRIPTION_STATE_IN_GRACE_PERIOD' => IapSubscription::STATUS_GRACE_PERIOD,
            // On hold (payment failed after grace) gives no Pro, like paused.
            'SUBSCRIPTION_STATE_ON_HOLD',
            'SUBSCRIPTION_STATE_PAUSED' => IapSubscription::STATUS_PAUSED,
            default                     => IapSubscription::STATUS_EXPIRED,
        };
    }

    /**
     * Google's CANCELED state: renewal is off, Pro lasts to the period end.
     */
    public static function googleCancelled(GoogleVerifiedSubscription $verified): bool
    {
        return $verified->state === 'SUBSCRIPTION_STATE_CANCELED';
    }

    /**
     * The last Apple transaction id we stored for the subscription (from its
     * newest receipt), or null.
     */
    private function lastAppleTransactionId(IapSubscription $subscription): ?string
    {
        $transactionId = IapReceipt::query()
            ->where('iap_subscription_id', $subscription->id)
            ->whereNotNull('transaction_id')
            ->orderByDesc('id')
            ->value('transaction_id');

        return is_string($transactionId) ? $transactionId : null;
    }

    private function isAtLeastAsNew(?Carbon $verifiedEnd, ?Carbon $storedEnd): bool
    {
        return $storedEnd === null || ($verifiedEnd !== null && $verifiedEnd->gte($storedEnd));
    }

    /**
     * @return array{code: string, context: array<string, mixed>}
     */
    private function rowConflict(string $kind, string $source, IapSubscription $existing, ?Carbon $verifiedEnd): array
    {
        return [
            'code'    => 'ERR_SUB_002',
            'context' => [
                'conflict' => [
                    'kind'                 => $kind,
                    'attemptedSource'      => $source,
                    'existingSubscription' => [
                        'source'              => $source,
                        'currentPeriodEndsAt' => $existing->current_period_ends_at?->toIso8601String()
                            ?? $verifiedEnd?->toIso8601String(),
                    ],
                ],
            ],
        ];
    }

    // ──────────────────────────────────────────────────────────────────────
    // Shared helpers
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Apple: `appAccountToken` (UUID) must match `users.uuid`.
     * Google: `obfuscatedExternalAccountId` (SHA-256 hex of user.uuid) must match.
     *
     * If neither token is present we accept the binding (the store is the
     * authoritative authenticated source — mobile populates the token but it
     * is best-effort; the Sanctum bearer still scopes the request).
     */
    private function matchesAuthenticatedUser(
        AppleVerifiedTransaction|GoogleVerifiedSubscription $verified,
        User $user,
    ): bool {
        if ($verified instanceof AppleVerifiedTransaction) {
            $token = $verified->appAccountToken;
            if ($token === null || $token === '') {
                return true;
            }

            // Apple's appAccountToken is a UUID; mobile populates with user->uuid.
            return strcasecmp($token, (string) $user->uuid) === 0;
        }

        $token = $verified->obfuscatedAccountId;
        if ($token === null || $token === '') {
            return true;
        }

        $expected = hash('sha256', (string) $user->uuid);

        return hash_equals($expected, $token);
    }

    /**
     * Build the `existingSubscription` conflict payload when there's no
     * matching iap_subscriptions row yet (family sharing, binding mismatch).
     * Mobile (subscriptionConflict.ts:21–25) hard-requires a non-null object —
     * the receipt's reported source + expiry is what we have to work with.
     *
     * @return array{source: string, currentPeriodEndsAt: string|null}
     */
    private function existingSubscriptionFromVerified(
        AppleVerifiedTransaction|GoogleVerifiedSubscription $verified,
        string $source,
    ): array {
        $endsAt = $verified instanceof AppleVerifiedTransaction
            ? $verified->expiresDate
            : $verified->expiryTime;

        return [
            'source'              => $source,
            'currentPeriodEndsAt' => $endsAt?->toIso8601String(),
        ];
    }

    /**
     * Write a receipt row. The raw blob is stored for audit; pseudonymisation
     * nulls it later.
     */
    private function writeReceipt(
        IapSubscription $subscription,
        string $store,
        AppleVerifiedTransaction|GoogleVerifiedSubscription $verified,
        User $user,
    ): void {
        $data = [
            'user_id'             => $user->id,
            'iap_subscription_id' => $subscription->id,
            'store'               => $store,
            'product_id'          => $verified->productId,
            'tier'                => 'pro',
            'environment'         => $store === IapSubscription::STORE_APPLE
                && $verified instanceof AppleVerifiedTransaction
                && $verified->isSandbox
                    ? IapReceipt::ENV_SANDBOX
                    : IapReceipt::ENV_PRODUCTION,
            'amount_smallest_unit' => $verified->amountSmallestUnit,
            'amount_decimals'      => $verified->amountDecimals,
            'amount_currency'      => $verified->amountCurrency,
        ];

        if ($verified instanceof AppleVerifiedTransaction) {
            $data['original_transaction_id'] = $verified->originalTransactionId;
            $data['transaction_id'] = $verified->transactionId;
            $data['apple_app_account_token'] = $verified->appAccountToken;
            $data['receipt_blob'] = $verified->rawJws;
            $data['period_starts_at'] = $verified->purchaseDate;
            $data['period_ends_at'] = $verified->expiresDate;
        } else {
            /** @var GoogleVerifiedSubscription $verified */
            $data['google_obfuscated_account_id'] = $verified->obfuscatedAccountId;
            $data['receipt_blob'] = $verified->purchaseToken;
            $data['period_starts_at'] = $verified->startTime;
            $data['period_ends_at'] = $verified->expiryTime;
        }

        try {
            Savepoint::forModel(IapReceipt::class, fn () => IapReceipt::query()->create($data));
        } catch (QueryException $e) {
            // Duplicate receipt row for the same originalTransactionId is fine
            // (mobile retry storm). Log and move on — the subscription row is
            // already idempotent on its own key.
            if ($this->isDuplicateKeyError($e)) {
                Log::info('iap.receipt.duplicate', [
                    'store'   => $store,
                    'sub_id'  => $subscription->id,
                    'user_id' => $user->id,
                ]);

                return;
            }

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function appendEvent(IapSubscription $aggregate, string $eventClass, array $payload): void
    {
        // Two concurrent webhook deliveries for the same aggregate (e.g.
        // SUBSCRIBED + DID_RENEW arriving simultaneously) used to both read the
        // same max(aggregate_version) and race to insert maxVersion+1 — one
        // would commit, the other would hit the unique constraint on
        // (aggregate_uuid, aggregate_version) and be lost via the outer
        // Throwable catch in the webhook controllers. Hold the aggregate's
        // event rows under lockForUpdate so the max read + insert is atomic
        // for the duration of the enclosing DB::transaction().
        /** @var int $maxVersion */
        $maxVersion = (int) IapSubscriptionEvent::query()
            ->where('aggregate_uuid', $aggregate->id)
            ->lockForUpdate()
            ->max('aggregate_version');

        IapSubscriptionEvent::query()->create([
            'id'                => (string) Str::uuid(),
            'aggregate_uuid'    => $aggregate->id,
            'aggregate_version' => $maxVersion + 1,
            'event_class'       => $eventClass,
            'event_payload'     => $payload,
            'metadata'          => [
                'recordedAt' => now()->toIso8601String(),
                'store'      => $aggregate->store,
            ],
            'created_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
        ]);
    }

    /**
     * @param array<string, mixed> $input  unverified request body — withdrawalConsent
     *                                     is the only field we read.
     */
    private function writeConsentLogIfPresent(
        User $user,
        IapSubscription $subscription,
        array $input,
        ?string $remoteIp,
        ?string $userAgent,
    ): void {
        $consent = $input['withdrawalConsent'] ?? null;
        if (! is_array($consent)) {
            Log::debug('iap.verify.withdrawal_consent_absent', [
                'user_id'         => $user->id,
                'subscription_id' => $subscription->id,
            ]);

            return;
        }

        if (! $this->consent->isWellFormed($consent)) {
            Log::warning('iap.verify.withdrawal_consent_malformed', [
                'user_id' => $user->id,
            ]);

            return;
        }

        $ipHash = hash_hmac('sha256', $remoteIp ?? '0.0.0.0', (string) config('app.key'));

        SubscriptionConsentLog::query()->create([
            'user_id'         => $user->id,
            'subscription_id' => null, // FK targets cashier subscriptions; IAP path uses nullable.
            'consent_text'    => (string) $consent['consentText'],
            'consent_version' => (int) $consent['version'],
            'shown_at'        => $consent['shownAt'],
            'accepted_at'     => $consent['acceptedAt'],
            'ip_hash'         => $ipHash,
            'user_agent'      => $userAgent,
        ]);
    }

    /**
     * A unique-index violation, and nothing else: MySQL and MariaDB driver
     * code 1062, SQLite's "UNIQUE constraint failed", or the framework's own
     * exception for it, which also covers PostgreSQL. Other integrity
     * errors (SQLSTATE 23000 also covers NOT NULL and foreign keys) are bugs,
     * not races.
     */
    private function isDuplicateKeyError(QueryException $e): bool
    {
        if ($e instanceof UniqueConstraintViolationException) {
            return true;
        }

        $driverCode = $e->errorInfo[1] ?? null;
        if ((int) $driverCode === 1062) {
            return true;
        }

        return str_contains($e->getMessage(), 'UNIQUE constraint failed');
    }
}
