<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Payee;

use App\Domain\Compliance\Models\KycVerification;
use App\Models\User;

/**
 * The name an account is held in, as the customer's latest completed
 * identity check read it from their document. A payee name check shows
 * this name, never the display name the customer chose.
 */
final class VerifiedHolderNames
{
    public function forUser(User $user): ?string
    {
        return $this->forUsers([$user])[(string) $user->uuid] ?? null;
    }

    /**
     * @param  iterable<User>  $users
     * @return array<string, string> the verified name by user uuid; a user
     *                               without a completed identity check is left out
     */
    public function forUsers(iterable $users): array
    {
        $uuids = [];
        foreach ($users as $user) {
            $uuids[(int) $user->id] = (string) $user->uuid;
        }
        if ($uuids === []) {
            return [];
        }

        $names = [];
        KycVerification::query()
            ->whereIn('user_id', array_keys($uuids))
            ->where('status', KycVerification::STATUS_COMPLETED)
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->get()
            ->each(function (KycVerification $check) use (&$names, $uuids): void {
                $uuid = $uuids[(int) $check->user_id] ?? null;
                if ($uuid === null || isset($names[$uuid])) {
                    return;
                }

                $first = trim((string) $check->first_name);
                $last = trim((string) $check->last_name);
                if ($first !== '' && $last !== '') {
                    $names[$uuid] = mb_substr($first . ' ' . $last, 0, 140);
                }
            });

        return $names;
    }
}
