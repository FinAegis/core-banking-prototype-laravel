<?php

declare(strict_types=1);

namespace App\Domain\Shared\EventSourcing;

use BackedEnum;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Stores an enum of an event as its value and reads it back. Without it the
 * object normalizer wrote every getter of the enum and could not read any of
 * it, so a stream with such an event could not be loaded again. Events stored
 * that way are read too: their data has the value under "value".
 */
final class BackedEnumNormalizer implements NormalizerInterface, DenormalizerInterface
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): int|string
    {
        assert($data instanceof BackedEnum);

        return $data->value;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof BackedEnum;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): BackedEnum
    {
        $value = is_array($data) ? ($data['value'] ?? null) : $data;
        $case = is_subclass_of($type, BackedEnum::class) && (is_int($value) || is_string($value)) ? $type::tryFrom($value) : null;

        return $case ?? throw new NotNormalizableValueException("The stored data is not a value of {$type}.");
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return is_subclass_of($type, BackedEnum::class);
    }

    /**
     * @return array<class-string, bool>
     */
    public function getSupportedTypes(?string $format): array
    {
        return [BackedEnum::class => true];
    }
}
