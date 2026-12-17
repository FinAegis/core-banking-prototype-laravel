<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Models;

use App\Domain\Shared\Traits\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Persistent cardholder model linked to KYC verification.
 *
 * @property string $id
 * @property string $user_id
 * @property string|null $provider
 * @property string $first_name
 * @property string $last_name
 * @property string|null $email
 * @property string|null $phone
 * @property string $kyc_status
 * @property string|null $kyc_stage
 * @property string|null $kyc_rejection_reason
 * @property string|null $issuer_cardholder_id
 * @property string|null $shipping_address_line1
 * @property string|null $shipping_address_line2
 * @property string|null $shipping_city
 * @property string|null $shipping_state
 * @property string|null $shipping_postal_code
 * @property string|null $shipping_country
 * @property array<string, mixed>|null $verification_data
 * @property \Illuminate\Support\Carbon|null $verified_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class Cardholder extends Model
{
    use HasUuids;
    use UsesTenantConnection;

    protected $table = 'cardholders';

    protected $fillable = [
        'user_id',
        'provider',
        'first_name',
        'last_name',
        'email',
        'phone',
        'kyc_status',
        'kyc_stage',
        'kyc_rejection_reason',
        'issuer_cardholder_id',
        'shipping_address_line1',
        'shipping_address_line2',
        'shipping_city',
        'shipping_state',
        'shipping_postal_code',
        'shipping_country',
        'verification_data',
        'verified_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'verification_data' => 'encrypted:array',
            'verified_at'       => 'datetime',
        ];
    }

    /**
     * Lepo cardholders keep no date of birth (owner decision 2026-12-17; the
     * card issuer takes it from the identity check). A model that was loaded
     * before the 2026_12_17 data migration and saved afterwards would write
     * the old value back, so every save drops it.
     */
    protected static function booted(): void
    {
        static::saving(function (Cardholder $cardholder): void {
            $data = $cardholder->verification_data;
            if ($cardholder->provider === 'lepo' && is_array($data) && array_key_exists('date_of_birth', $data)) {
                unset($data['date_of_birth']);
                $cardholder->verification_data = $data;
            }
        });
    }

    public function isVerified(): bool
    {
        return $this->kyc_status === 'verified' && $this->verified_at !== null;
    }

    public function getFullName(): string
    {
        return trim($this->first_name . ' ' . $this->last_name);
    }

    /**
     * @return BelongsTo<\App\Models\User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class);
    }

    /**
     * @return HasMany<Card, $this>
     */
    public function cards(): HasMany
    {
        return $this->hasMany(Card::class);
    }

    /**
     * @return HasOne<CardFundingAccount, $this>
     */
    public function fundingAccount(): HasOne
    {
        return $this->hasOne(CardFundingAccount::class);
    }

    public function getShippingAddress(): string
    {
        $parts = array_filter([
            $this->shipping_address_line1,
            $this->shipping_address_line2,
            $this->shipping_city,
            $this->shipping_state,
            $this->shipping_postal_code,
            $this->shipping_country,
        ]);

        return implode(', ', $parts);
    }
}
