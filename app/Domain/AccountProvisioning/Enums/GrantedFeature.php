<?php

declare(strict_types=1);

namespace App\Domain\AccountProvisioning\Enums;

/**
 * Features an operator can switch on for one user (user_feature_grants).
 */
enum GrantedFeature: string
{
    /** The Lepo card pilot: cards, top-ups and withdrawals. */
    case Cards = 'cards';

    /**
     * Zelta's prices before the start date: the top-up fee switch counts as
     * on and Zelta Pro is offered in the app, for this user only.
     */
    case EarlyPrices = 'early_prices';

    public function label(): string
    {
        return match ($this) {
            self::Cards       => 'Cards',
            self::EarlyPrices => 'Early prices',
        };
    }
}
