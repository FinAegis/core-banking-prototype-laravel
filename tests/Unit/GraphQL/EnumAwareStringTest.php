<?php

declare(strict_types=1);

use App\Domain\CrossChain\Enums\BridgeStatus;
use App\GraphQL\Scalars\EnumAwareString;
use GraphQL\Error\SerializationError;
use GraphQL\Type\Definition\Type;

uses(Tests\TestCase::class);

it('is the String type of the running application', function () {
    expect(Type::string())->toBeInstanceOf(EnumAwareString::class);
});

it('answers with the value behind an enum and keeps other values as they are', function () {
    expect(Type::string()->serialize(BridgeStatus::COMPLETED))->toBe('completed')
        ->and(Type::string()->serialize('plain'))->toBe('plain')
        ->and(Type::string()->serialize(12))->toBe('12');
});

it('still refuses a value that is not text', function () {
    Type::string()->serialize(['a']);
})->throws(SerializationError::class);
