<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Compliance\Models\KycVerification;
use App\Models\User;
use DateTimeInterface;
use Throwable;

/**
 * Reads the verified identity of customers: their latest completed identity
 * check. Sanctions screening and the payee name check use it instead of the
 * display name, which the customer can change at any time.
 */
final class VerifiedIdentities
{
    public function forUser(User $user): ?VerifiedIdentity
    {
        return $this->forUsers([$user])[(string) $user->uuid] ?? null;
    }

    /**
     * @param  iterable<User>  $users
     * @return array<string, VerifiedIdentity> by user uuid; a user without a
     *                                         completed identity check is left out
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

        $identities = [];
        KycVerification::query()
            ->whereIn('user_id', array_keys($uuids))
            ->where('type', KycVerification::TYPE_IDENTITY)
            ->where('status', KycVerification::STATUS_COMPLETED)
            ->whereIn('provider', (array) config('sepa.identity_providers', ['ondato']))
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->get()
            ->each(function (KycVerification $check) use (&$identities, $uuids): void {
                $uuid = $uuids[(int) $check->user_id] ?? null;
                if ($uuid === null || isset($identities[$uuid])) {
                    return;
                }

                try {
                    $first = trim((string) $check->first_name);
                    $middle = trim((string) $check->middle_name);
                    $last = trim((string) $check->last_name);
                } catch (Throwable) {
                    // A name that cannot be decrypted is no name: the next
                    // identity check, or none.
                    return;
                }
                if ($first === '' || $last === '') {
                    return;
                }

                $identities[$uuid] = new VerifiedIdentity($first, $middle, $last, self::date($check->date_of_birth), self::nationality($check->nationality), self::nationality($check->document_country));
            });

        return $identities;
    }

    private static function date(mixed $date): ?string
    {
        if ($date instanceof DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}/', $date) === 1 ? substr($date, 0, 10) : null;
    }

    private static function nationality(mixed $nationality): ?string
    {
        $code = strtoupper(trim((string) $nationality));

        return $code !== '' ? mb_substr($code, 0, 3) : null;
    }
}
