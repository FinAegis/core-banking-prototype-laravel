<?php

declare(strict_types=1);

namespace App\GraphQL\Scalars;

use BackedEnum;
use GraphQL\Type\Definition\StringType;
use GraphQL\Type\Definition\Type;

/**
 * The built-in String type, able to answer with a backed enum.
 *
 * Many models cast a column to an enum while the schema calls the field a
 * String. The library refuses such a value, so every query that asked for the
 * field failed. This type answers with the value behind the enum.
 */
final class EnumAwareString extends StringType
{
    public static function register(): void
    {
        if (! Type::string() instanceof self) {
            Type::overrideStandardTypes([new self()]);
        }
    }

    public function serialize($value): string
    {
        return parent::serialize($value instanceof BackedEnum ? $value->value : $value);
    }
}
