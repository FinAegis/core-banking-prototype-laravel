<?php

declare(strict_types=1);

use App\Domain\AgentProtocol\Enums\KycVerificationLevel;
use App\Domain\AgentProtocol\Events\AgentKycInitiated;
use Spatie\EventSourcing\EventSerializers\JsonEventSerializer;

// The tests use their own event serializer, so this one names the real one.

it('stores an enum of an event as its value and reads it back', function (): void {
    $serializer = new JsonEventSerializer();
    $json = $serializer->serialize(new AgentKycInitiated('agent', 'did:example:1', KycVerificationLevel::ENHANCED, ['government_id'], now()));

    expect(json_decode($json, true)['verificationLevel'])->toBe('enhanced');

    $event = $serializer->deserialize(AgentKycInitiated::class, $json, 1);
    assert($event instanceof AgentKycInitiated);
    expect($event->verificationLevel)->toBe(KycVerificationLevel::ENHANCED);
});

it('reads an enum that was stored with all its getters', function (): void {
    $serializer = new JsonEventSerializer();
    $data = json_decode($serializer->serialize(new AgentKycInitiated('agent', 'did:example:1', KycVerificationLevel::BASIC, [], now())), true);
    $data['verificationLevel'] = ['maxTransactionLimit' => 10000.0, 'name' => 'BASIC', 'value' => 'basic'];

    $event = $serializer->deserialize(AgentKycInitiated::class, (string) json_encode($data), 1);
    assert($event instanceof AgentKycInitiated);
    expect($event->verificationLevel)->toBe(KycVerificationLevel::BASIC);
});
