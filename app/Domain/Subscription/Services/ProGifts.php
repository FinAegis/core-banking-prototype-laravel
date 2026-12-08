<?php

declare(strict_types=1);

namespace App\Domain\Subscription\Services;

use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Subscription\Models\ProGift;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Zelta Pro given by an operator, without a store purchase, with an audit row
 * for each change.
 *
 * A gift gives Pro until its end date. The app shows it as plan pro_gift from
 * source gift_code. A paid subscription always wins over a gift, and a gift
 * never blocks a purchase or uses up the free trial.
 *
 * The gift and the audit row are written one after the other, not in one
 * transaction: AuditLog runs on the tenant connection, and a transaction
 * across both connections can deadlock.
 */
class ProGifts
{
    public const AUDIT_GIVEN = 'pro_gift.given';

    public const AUDIT_REVOKED = 'pro_gift.revoked';

    public const MAX_MONTHS = 24;

    public function active(User $user): ?ProGift
    {
        /** @var ProGift|null $gift */
        $gift = ProGift::query()
            ->where('user_id', $user->id)
            ->active()
            ->orderByDesc('ends_at')
            ->first();

        return $gift;
    }

    /**
     * Gives Pro from now for the given number of months.
     *
     * @param  string  $via  where the operator acted: admin or console
     * @return ProGift|null null when the user already has a gift that gives Pro
     */
    public function give(User $user, int $months, User $operator, ?string $note, string $via): ?ProGift
    {
        if ($months < 1 || $months > self::MAX_MONTHS) {
            throw new InvalidArgumentException('A Pro gift lasts from 1 to ' . self::MAX_MONTHS . ' months.');
        }

        if ($this->active($user) !== null) {
            return null;
        }

        $note = $note !== null ? trim($note) : null;
        $starts = now();

        $gift = ProGift::query()->create([
            'user_id'    => $user->id,
            'starts_at'  => $starts,
            'ends_at'    => $starts->copy()->addMonthsNoOverflow($months),
            'granted_by' => $operator->id,
            'note'       => $note === '' || $note === null ? null : Str::limit($note, 255, ''),
        ]);

        $this->audit($user, self::AUDIT_GIVEN, $gift, $operator, $via);

        return $gift;
    }

    /**
     * Ends the user's gift now.
     *
     * @return bool false when the user had no gift that gives Pro
     */
    public function revoke(User $user, User $operator, string $via): bool
    {
        $gift = $this->active($user);
        if ($gift === null) {
            return false;
        }

        $gift->forceFill(['revoked_at' => now(), 'revoked_by' => $operator->id])->save();
        $this->audit($user, self::AUDIT_REVOKED, $gift, $operator, $via);

        return true;
    }

    private function audit(User $user, string $action, ProGift $gift, User $operator, string $via): void
    {
        $values = ['gift_id' => $gift->id, 'ends_at' => $gift->ends_at->toIso8601String()];
        $metadata = ['operator_user_id' => $operator->id, 'via' => $via];

        try {
            $log = new AuditLog();
            $log->user_uuid = $user->uuid;
            $log->action = $action;
            $log->auditable_type = $user::class;
            $log->auditable_id = (string) $user->getKey();
            $log->old_values = $action === self::AUDIT_REVOKED ? $values : null;
            $log->new_values = $action === self::AUDIT_GIVEN ? $values : null;
            $log->metadata = $metadata;
            $log->ip_address = request()->ip();
            $log->user_agent = Str::limit((string) request()->userAgent(), 255, '');
            $log->tags = 'pro-gift';
            $log->save();
        } catch (Throwable $e) {
            // The change is made; a lost audit row must not undo or fail it.
            Log::error('Pro gift audit row could not be written', [
                'action'  => $action,
                'user_id' => $user->getKey(),
                ...$metadata,
            ]);
            report($e);
        }
    }
}
