<?php

namespace FinAegis\Tests;

use FinAegis\Resources\Webhooks;
use PHPUnit\Framework\TestCase;

/**
 * The platform sends `X-Webhook-Signature: sha256=<hex>`, the HMAC-SHA256 of
 * the raw body keyed with the webhook secret.
 *
 * @covers \FinAegis\Resources\Webhooks
 */
final class WebhookSignatureTest extends TestCase
{
    private const SECRET = 'whsec_test_secret';

    private const PAYLOAD = '{"event":"transfer.completed","data":{"uuid":"t-1","amount":"25.00"}}';

    /** The header value as the platform builds it (WebhookService::generateSignature). */
    private static function platformSignature(string $payload, string $secret): string
    {
        return 'sha256='.hash_hmac('sha256', $payload, $secret);
    }

    public function testNamesTheHeaderThePlatformSends(): void
    {
        self::assertSame('X-Webhook-Signature', Webhooks::SIGNATURE_HEADER);
        self::assertSame('HTTP_X_WEBHOOK_SIGNATURE', Webhooks::SIGNATURE_SERVER_KEY);
    }

    public function testAcceptsTheSha256PrefixedHeader(): void
    {
        $signature = self::platformSignature(self::PAYLOAD, self::SECRET);

        self::assertTrue(Webhooks::verifySignature(self::PAYLOAD, $signature, self::SECRET));
    }

    public function testAcceptsTheBareHexDigest(): void
    {
        $signature = hash_hmac('sha256', self::PAYLOAD, self::SECRET);

        self::assertTrue(Webhooks::verifySignature(self::PAYLOAD, $signature, self::SECRET));
    }

    public function testRefusesAChangedBody(): void
    {
        $signature = self::platformSignature(self::PAYLOAD, self::SECRET);
        $tampered = str_replace('25.00', '2500.00', self::PAYLOAD);

        self::assertFalse(Webhooks::verifySignature($tampered, $signature, self::SECRET));
    }

    public function testRefusesASignatureMadeWithAnotherSecret(): void
    {
        $signature = self::platformSignature(self::PAYLOAD, 'another-secret');

        self::assertFalse(Webhooks::verifySignature(self::PAYLOAD, $signature, self::SECRET));
    }

    public function testRefusesAMissingOrEmptySignatureOrSecret(): void
    {
        $signature = self::platformSignature(self::PAYLOAD, self::SECRET);

        self::assertFalse(Webhooks::verifySignature(self::PAYLOAD, null, self::SECRET));
        self::assertFalse(Webhooks::verifySignature(self::PAYLOAD, '', self::SECRET));
        self::assertFalse(Webhooks::verifySignature(self::PAYLOAD, 'sha256=', self::SECRET));
        self::assertFalse(Webhooks::verifySignature(self::PAYLOAD, $signature, ''));
    }
}
