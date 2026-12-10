<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\CardIssuance\Providers\CardProviderSelector;
use App\Support\ErrorResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Closes a card API whose provider is off, before any provider is called.
 *
 * - `card.api:fincard`: the FinCard-only endpoints, open while "fincard" is
 *   in CARD_PROVIDERS_ENABLED.
 * - `card.api:legacy`: the older card API (/v1/cards, /v1/cardholders) that
 *   issues through CARD_ISSUER, open while cardissuance.legacy_api_enabled
 *   (CARD_LEGACY_API_ENABLED; by default only with the demo issuer).
 *
 * A closed API answers ERR_CARDS_022 (cards are not available for this
 * account yet). GraphQL fields use the same rule through @cardApi.
 */
final class CardApiAvailable
{
    public function handle(Request $request, Closure $next, string $api): Response
    {
        return self::isOpen($api) ? $next($request) : ErrorResponse::make('ERR_CARDS_022');
    }

    public static function isOpen(string $api): bool
    {
        return match ($api) {
            'fincard' => in_array('fincard', CardProviderSelector::listFromConfig('cardissuance.providers.enabled'), true),
            'legacy'  => (bool) config('cardissuance.legacy_api_enabled', false),
            default   => false,
        };
    }
}
