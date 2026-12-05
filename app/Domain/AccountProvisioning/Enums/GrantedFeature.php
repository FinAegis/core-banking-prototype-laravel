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

    public function label(): string
    {
        return match ($this) {
            self::Cards => 'Cards',
        };
    }
}
