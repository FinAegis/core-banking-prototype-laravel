<?php

/**
 * IapVerifyRequest — Plan B Slice 2 validation for POST /api/v1/subscription/iap/verify.
 *
 * Wire shape per spec §5.1 / §7. `platform` field discriminates Apple vs
 * Google. `originalTransactionId` is the StoreKit 2 stable id on Apple (on
 * Google the app sends the order id, which is not used).
 *
 * The app's client turns body keys into snake_case
 * ({platform, receipt, original_transaction_id}); older builds and tools send
 * camelCase. Both spellings are accepted: snake_case is copied onto the
 * camelCase key before validation when the camelCase key is absent.
 *
 * `productId` is optional: the plan comes from the verified receipt. When it
 * is sent it must match the receipt's product (checked in the service).
 */

declare(strict_types=1);

namespace App\Domain\Subscription\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @property-read string                            $platform
 * @property-read string                            $receipt
 * @property-read string|null                       $originalTransactionId
 * @property-read string|null                       $productId
 * @property-read string|null                       $appVersion
 * @property-read string                            $currency
 * @property-read array<string, mixed>|null         $withdrawalConsent
 */
final class IapVerifyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** snake_case body key → the camelCase key the rules and service read. */
    private const SNAKE_ALIASES = [
        'original_transaction_id' => 'originalTransactionId',
        'product_id'              => 'productId',
        'app_version'             => 'appVersion',
        'withdrawal_consent'      => 'withdrawalConsent',
    ];

    /** snake_case keys inside withdrawalConsent. */
    private const CONSENT_ALIASES = [
        'shown_at'     => 'shownAt',
        'accepted_at'  => 'acceptedAt',
        'consent_text' => 'consentText',
    ];

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (self::SNAKE_ALIASES as $snake => $camel) {
            if (! $this->has($camel) && $this->has($snake)) {
                $merge[$camel] = $this->input($snake);
            }
        }

        $consent = $merge['withdrawalConsent'] ?? $this->input('withdrawalConsent');
        if (is_array($consent)) {
            foreach (self::CONSENT_ALIASES as $snake => $camel) {
                if (! array_key_exists($camel, $consent) && array_key_exists($snake, $consent)) {
                    $consent[$camel] = $consent[$snake];
                }
            }
            $merge['withdrawalConsent'] = $consent;
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'platform'              => ['required', 'string', 'in:apple_iap,google_play'],
            'receipt'               => ['required', 'string', 'min:1'],
            'originalTransactionId' => ['nullable', 'string', 'min:1'],
            'productId'             => ['nullable', 'string', 'min:1', 'max:255'],
            'appVersion'            => ['nullable', 'string'],
            // Stores charge in the buyer's local currency; any ISO 4217 code is
            // accepted and only kept for the record.
            'currency' => ['nullable', 'string', 'size:3'],
            // Optional in v1.3.0 — required from v1.3.1 (§8.6).
            'withdrawalConsent'             => ['nullable', 'array'],
            'withdrawalConsent.given'       => ['required_with:withdrawalConsent', 'boolean'],
            'withdrawalConsent.shownAt'     => ['required_with:withdrawalConsent', 'string'],
            'withdrawalConsent.acceptedAt'  => ['required_with:withdrawalConsent', 'string'],
            'withdrawalConsent.consentText' => ['required_with:withdrawalConsent', 'string', 'min:1'],
            'withdrawalConsent.version'     => ['required_with:withdrawalConsent', 'integer', 'min:1'],
        ];
    }
}
