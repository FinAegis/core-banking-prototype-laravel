<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services\Send;

use App\Domain\Wallet\Exceptions\NewReceiverLimitException;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Facades\Cache;

/**
 * How many receiver token accounts the Solana sponsor opens per UTC day.
 *
 * A person's unit is taken at prepare, once per receiver and token, so
 * preparing the same send again (after a cancel or an expired blockhash)
 * costs nothing more. The shared unit is taken only at broadcast, so
 * prepared sends that are never submitted cannot use up the day for
 * everyone; prepare only checks that some is left. A broadcast the network
 * refuses opens nothing and gives its shared unit back. The counters only
 * grow through Cache::add + increment.
 */
final class NewReceiverAllowance
{
    private const MESSAGE = 'This receiver has no account for this token yet, and today\'s limit for opening such accounts is reached. Please try again tomorrow.';

    /**
     * @throws NewReceiverLimitException
     */
    public static function reserveForPerson(User $user, string $recipientBase58, string $assetSymbol): void
    {
        if (self::globalUsedToday() >= self::globalLimit()) {
            throw new NewReceiverLimitException(self::MESSAGE);
        }

        $ttl = self::ttl();
        $receiverKey = self::personKey($user) . ":to:{$assetSymbol}:{$recipientBase58}";
        if (! Cache::add($receiverKey, 1, $ttl)) {
            return;
        }

        $personKey = self::personKey($user);
        Cache::add($personKey, 0, $ttl);
        if ((int) Cache::increment($personKey) > self::personLimit()) {
            Cache::decrement($personKey);
            Cache::forget($receiverKey);

            throw new NewReceiverLimitException(self::MESSAGE);
        }
    }

    /**
     * Take today's shared unit right before the broadcast.
     *
     * @throws NewReceiverLimitException
     */
    public static function takeShared(): void
    {
        $key = self::globalKey();
        Cache::add($key, 0, self::ttl());
        if ((int) Cache::increment($key) > self::globalLimit()) {
            Cache::decrement($key);

            throw new NewReceiverLimitException(self::MESSAGE);
        }
    }

    public static function giveSharedBack(): void
    {
        $key = self::globalKey();
        if ((int) Cache::get($key, 0) > 0) {
            Cache::decrement($key);
        }
    }

    public static function globalUsedToday(): int
    {
        return (int) Cache::get(self::globalKey(), 0);
    }

    public static function globalKey(): string
    {
        return 'wallet:solana:new-receiver:' . now()->utc()->format('Y-m-d') . ':global';
    }

    private static function personKey(User $user): string
    {
        return 'wallet:solana:new-receiver:' . now()->utc()->format('Y-m-d') . ':user:' . $user->id;
    }

    private static function personLimit(): int
    {
        return (int) config('wallet.solana.new_receiver_accounts.per_user_daily', 1);
    }

    private static function globalLimit(): int
    {
        return (int) config('wallet.solana.new_receiver_accounts.global_daily', 10);
    }

    private static function ttl(): DateTimeInterface
    {
        return now()->utc()->endOfDay()->addHour();
    }
}
