<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\AccountProvisioning\Enums\GrantedFeature;
use App\Domain\AccountProvisioning\Services\FeatureGrants;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Whether a card top-up carries Zelta's fee. All three must hold: the
 * switch is on for the user (PRICING_TOPUP_FEES_ENABLED for everyone, or the
 * user has early prices), PRICING_FEE_WALLET_EVM is a valid address, and the
 * request comes from a build that can show and check the fee
 * (topup_fee_v1). Otherwise every Zelta fee field is 0.
 */
final class TopUpFeeSwitch
{
    public function __construct(private readonly FeatureGrants $grants = new FeatureGrants())
    {
    }

    public function charges(Request $request): bool
    {
        $user = $request->user();

        return $this->onFor($user instanceof User ? $user : null)
            && $this->feeWallet() !== null
            && ClientCapabilities::fromRequest($request)->has(ClientCapabilities::TOPUP_FEE_V1);
    }

    /**
     * Whether the switch is on for this user: for everyone, or for a user an
     * operator gave early prices (user_feature_grants early_prices).
     */
    public function onFor(?User $user): bool
    {
        if ((bool) config('pricing.topup_fees.enabled', false)) {
            return true;
        }

        return $user !== null && $this->grants->has($user, GrantedFeature::EarlyPrices);
    }

    /**
     * The EVM wallet that receives Zelta's fee, in lower case, or null when
     * none is set or the value is not an address.
     */
    public function feeWallet(): ?string
    {
        $wallet = trim((string) config('pricing.topup_fees.fee_wallet', ''));

        return preg_match('/^0x[0-9a-fA-F]{40}$/', $wallet) === 1 ? strtolower($wallet) : null;
    }
}
