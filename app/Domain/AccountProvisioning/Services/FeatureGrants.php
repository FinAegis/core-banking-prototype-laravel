<?php

declare(strict_types=1);

namespace App\Domain\AccountProvisioning\Services;

use App\Domain\AccountProvisioning\Enums\GrantedFeature;
use App\Domain\AccountProvisioning\Models\FeatureGrant;
use App\Domain\Compliance\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Switches a feature on or off for one user, with an audit row for each change.
 *
 * The grant and the audit row are written one after the other, not in one
 * transaction: AuditLog runs on the tenant connection, and a transaction
 * across both connections can deadlock.
 */
class FeatureGrants
{
    public const AUDIT_GRANTED = 'feature_grant.granted';

    public const AUDIT_REVOKED = 'feature_grant.revoked';

    public function has(User $user, GrantedFeature $feature): bool
    {
        return FeatureGrant::query()
            ->where('user_id', $user->id)
            ->where('feature', $feature->value)
            ->exists();
    }

    /**
     * @param  string  $via  where the operator acted: admin or console
     * @return bool false when the user already had the feature
     */
    public function grant(User $user, GrantedFeature $feature, User $operator, ?string $note, string $via): bool
    {
        $note = $note !== null ? trim($note) : null;

        $grant = FeatureGrant::query()->firstOrCreate(
            ['user_id' => $user->id, 'feature' => $feature->value],
            ['granted_by' => $operator->id, 'note' => $note === '' || $note === null ? null : Str::limit($note, 255, '')],
        );

        if (! $grant->wasRecentlyCreated) {
            return false;
        }

        $this->audit($user, self::AUDIT_GRANTED, $feature, $operator, $via);

        return true;
    }

    /**
     * @return bool false when the user did not have the feature
     */
    public function revoke(User $user, GrantedFeature $feature, User $operator, string $via): bool
    {
        $deleted = FeatureGrant::query()
            ->where('user_id', $user->id)
            ->where('feature', $feature->value)
            ->delete();

        if ($deleted === 0) {
            return false;
        }

        $this->audit($user, self::AUDIT_REVOKED, $feature, $operator, $via);

        return true;
    }

    private function audit(User $user, string $action, GrantedFeature $feature, User $operator, string $via): void
    {
        $values = ['feature' => $feature->value];
        $metadata = ['operator_user_id' => $operator->id, 'via' => $via];

        try {
            $log = new AuditLog();
            $log->user_uuid = $user->uuid;
            $log->action = $action;
            $log->auditable_type = $user::class;
            $log->auditable_id = (string) $user->getKey();
            $log->old_values = $action === self::AUDIT_REVOKED ? $values : null;
            $log->new_values = $action === self::AUDIT_GRANTED ? $values : null;
            $log->metadata = $metadata;
            $log->ip_address = request()->ip();
            $log->user_agent = Str::limit((string) request()->userAgent(), 255, '');
            $log->tags = 'feature-grant,' . $feature->value;
            $log->save();
        } catch (Throwable $e) {
            // The change is made; a lost audit row must not undo or fail it.
            Log::error('Feature grant audit row could not be written', [
                'action'  => $action,
                'user_id' => $user->getKey(),
                'feature' => $feature->value,
                ...$metadata,
            ]);
            report($e);
        }
    }
}
