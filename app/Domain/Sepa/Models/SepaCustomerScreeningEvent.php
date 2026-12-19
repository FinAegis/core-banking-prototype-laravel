<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * One step in a customer's sanctions screening history: a changed result
 * (hit, clear, unavailable), an operator's decision (confirmed, cleared) or
 * the freeze. Append-only, and kept after the user is deleted (legal review
 * of 2026-12-18, point S5).
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $user_uuid
 * @property string $event
 * @property string|null $entity_key
 * @property string|null $matched_name
 * @property string|null $list_name
 * @property string|null $subject_source
 * @property string|null $list_ref
 * @property int|null $operator_id
 * @property string|null $note
 * @property \Illuminate\Support\Carbon $created_at
 */
class SepaCustomerScreeningEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'sepa_customer_screening_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /**
     * @param array{entity_key?: ?string, matched_name?: ?string, list_name?: ?string, subject_source?: ?string, list_ref?: ?string, operator_id?: ?int, note?: ?string} $fields
     */
    public static function record(User $user, string $event, array $fields = []): self
    {
        return self::query()->create([
            'user_id'        => $user->id,
            'user_uuid'      => $user->uuid,
            'event'          => $event,
            'entity_key'     => isset($fields['entity_key']) ? mb_substr($fields['entity_key'], 0, 120) : null,
            'matched_name'   => isset($fields['matched_name']) ? mb_substr($fields['matched_name'], 0, 600) : null,
            'list_name'      => isset($fields['list_name']) ? mb_substr($fields['list_name'], 0, 100) : null,
            'subject_source' => $fields['subject_source'] ?? null,
            'list_ref'       => isset($fields['list_ref']) ? mb_substr($fields['list_ref'], 0, 190) : null,
            'operator_id'    => $fields['operator_id'] ?? null,
            'note'           => isset($fields['note']) ? mb_substr($fields['note'], 0, 2000) : null,
        ]);
    }
}
