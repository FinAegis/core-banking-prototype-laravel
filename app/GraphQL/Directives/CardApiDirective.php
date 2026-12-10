<?php

declare(strict_types=1);

namespace App\GraphQL\Directives;

use App\Http\Middleware\CardApiAvailable;
use Closure;
use GraphQL\Error\Error;
use Nuwave\Lighthouse\Exceptions\DefinitionException;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Schema\Directives\BaseDirective;
use Nuwave\Lighthouse\Schema\Values\FieldValue;
use Nuwave\Lighthouse\Support\Contracts\FieldMiddleware;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

/**
 * GraphQL counterpart of the `card.api:<api>` route middleware. A field marked
 * `@cardApi(api: "legacy")` answers "Cards are not available for your account
 * yet." without calling any card issuer while that card API is closed. The
 * rule is read at resolve time, so a cached schema follows the current value.
 */
class CardApiDirective extends BaseDirective implements FieldMiddleware
{
    public static function definition(): string
    {
        return /** @lang GraphQL */ <<<'GRAPHQL'
"""
Resolve the field only while the named card API is open (see the card.api route middleware).
"""
directive @cardApi(
  "The card API: legacy or fincard."
  api: String!
) on FIELD_DEFINITION
GRAPHQL;
    }

    public function handleField(FieldValue $fieldValue): void
    {
        $api = $this->directiveArgValue('api');
        if (! is_string($api) || $api === '') {
            throw new DefinitionException("@cardApi on {$fieldValue->getFieldName()} requires a non-empty api.");
        }

        $fieldValue->wrapResolver(fn (callable $resolver): Closure => function (mixed $root, array $args, GraphQLContext $context, ResolveInfo $resolveInfo) use ($resolver, $api) {
            if (! CardApiAvailable::isOpen($api)) {
                throw new Error((string) config('error_codes.ERR_CARDS_022.description', 'Cards are not available for your account yet.'));
            }

            return $resolver($root, $args, $context, $resolveInfo);
        });
    }
}
