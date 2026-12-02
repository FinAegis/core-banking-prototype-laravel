<?php

declare(strict_types=1);

namespace Zelta\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use Zelta\Contracts\PaymentHandlerInterface;
use Zelta\Contracts\SignerInterface;
use Zelta\DataObjects\PaymentConfig;
use Zelta\Exceptions\PaymentFailedException;
use Zelta\Exceptions\PaymentPolicyViolationException;
use Zelta\Exceptions\PaymentRequiredException;
use Zelta\Handlers\AutoDetectHandler;
use Zelta\Handlers\MppPaymentHandler;
use Zelta\Handlers\X402PaymentHandler;
use Zelta\ZeltaClient;

/**
 * Automatic payment is off by default. When it is on, every payment must
 * fit a ceiling and, when given, the allowed networks and recipients. A
 * refused requirement never reaches the signer.
 */
class PaymentPolicyTest extends TestCase
{
    private const PAY_TO = '0xAbCdEf0000000000000000000000000000000001';

    /** @var list<array{network: string, to: string, amount: string, timeout: int}> */
    private array $signed = [];

    private function signer(): SignerInterface
    {
        $test = $this;

        return new class ($test) implements SignerInterface {
            public function __construct(private readonly PaymentPolicyTest $test)
            {
            }

            public function sign(string $network, string $to, string $amount, string $asset, int $timeout, array $extra = []): array
            {
                $this->test->recordSignature($network, $to, $amount, $timeout);

                return ['signature' => 'sig', 'authorization' => ['to' => $to, 'value' => $amount]];
            }

            public function getAddress(): string
            {
                return '0xPayer';
            }
        };
    }

    public function recordSignature(string $network, string $to, string $amount, int $timeout): void
    {
        $this->signed[] = ['network' => $network, 'to' => $to, 'amount' => $amount, 'timeout' => $timeout];
    }

    /**
     * @param list<array<string, mixed>> $accepts
     */
    private function x402Challenge(array $accepts): Response
    {
        $payload = base64_encode((string) json_encode(['x402Version' => 2, 'accepts' => $accepts]));

        return new Response(402, ['X-Payment-Protocol' => 'x402', 'PAYMENT-REQUIRED' => $payload], '{}');
    }

    /**
     * @return array<string, mixed>
     */
    private function option(string $amount, string $network = 'eip155:8453', string $payTo = self::PAY_TO): array
    {
        return ['network' => $network, 'payTo' => $payTo, 'amount' => $amount, 'asset' => '0xUSDC', 'maxTimeoutSeconds' => 60];
    }

    private function client(PaymentConfig $config, MockHandler $mock, ?PaymentHandlerInterface $handler = null): ZeltaClient
    {
        $client = new ZeltaClient(config: $config, payment: $handler ?? new X402PaymentHandler($this->signer()));
        $prop = (new ReflectionClass($client))->getProperty('http');
        $prop->setValue($client, new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]));

        return $client;
    }

    private function autoPay(string $max = '1000000', ?array $networks = null, ?array $payTo = null): PaymentConfig
    {
        return new PaymentConfig(
            baseUrl: 'https://api.test',
            autoPay: true,
            maxAmountPerPayment: $max,
            allowedNetworks: $networks,
            allowedPayTo: $payTo,
            allowedAssets: ['0xusdc'],
        );
    }

    public function test_auto_pay_is_off_by_default_and_a_402_is_not_paid(): void
    {
        $config = new PaymentConfig(baseUrl: 'https://api.test');
        $this->assertFalse($config->autoPay);

        $client = $this->client($config, new MockHandler([$this->x402Challenge([$this->option('1')])]));

        $this->expectException(PaymentRequiredException::class);
        try {
            $client->get('/v1/paid');
        } finally {
            $this->assertSame([], $this->signed);
        }
    }

    public function test_auto_pay_without_a_ceiling_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('maxAmountPerPayment');

        new ZeltaClient(new PaymentConfig(baseUrl: 'https://api.test', autoPay: true), new X402PaymentHandler($this->signer()));
    }

    public function test_a_ceiling_that_is_not_a_whole_number_of_atomic_units_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ZeltaClient($this->autoPay('1.5'), new X402PaymentHandler($this->signer()));
    }

    public function test_auto_pay_with_a_handler_that_cannot_enforce_the_ceiling_is_refused(): void
    {
        $custom = new class () implements PaymentHandlerInterface {
            public function canHandle(ResponseInterface $response): bool
            {
                return true;
            }

            public function handlePaymentRequired(ResponseInterface $response, string $url): array
            {
                return ['X-Paid' => 'yes'];
            }
        };

        $this->expectException(InvalidArgumentException::class);

        new ZeltaClient($this->autoPay(), $custom);
    }

    public function test_it_refuses_an_amount_above_the_ceiling_without_signing(): void
    {
        $client = $this->client($this->autoPay('1000000'), new MockHandler([$this->x402Challenge([$this->option('1000001')])]));

        try {
            $client->get('/v1/paid');
            $this->fail('A payment above the ceiling was made.');
        } catch (PaymentPolicyViolationException $e) {
            $this->assertSame('1000001', $e->amount);
            $this->assertSame('eip155:8453', $e->network);
            $this->assertSame(self::PAY_TO, $e->payTo);
            $this->assertSame('amount_above_ceiling', $e->reason);
        }

        $this->assertSame([], $this->signed);
    }

    public function test_it_compares_amounts_as_whole_numbers_not_floats(): void
    {
        // 10^20 + 1 is above 10^20, though both are the same float.
        $client = $this->client($this->autoPay('100000000000000000000'), new MockHandler([$this->x402Challenge([$this->option('100000000000000000001')])]));

        $this->expectException(PaymentPolicyViolationException::class);
        $client->get('/v1/paid');
    }

    public function test_it_pays_an_amount_exactly_at_the_ceiling(): void
    {
        $client = $this->client($this->autoPay('1000000'), new MockHandler([
            $this->x402Challenge([$this->option('1000000')]),
            new Response(200, [], '{"ok":true}'),
        ]));

        $result = $client->get('/v1/paid');

        $this->assertTrue($result->paid);
        $this->assertSame([['network' => 'eip155:8453', 'to' => self::PAY_TO, 'amount' => '1000000', 'timeout' => 60]], $this->signed);
    }

    public function test_it_refuses_a_network_that_is_not_allowed(): void
    {
        $client = $this->client($this->autoPay('1000000', ['eip155:137']), new MockHandler([$this->x402Challenge([$this->option('10', 'eip155:8453')])]));

        try {
            $client->get('/v1/paid');
            $this->fail('A payment on a network that is not allowed was made.');
        } catch (PaymentPolicyViolationException $e) {
            $this->assertSame('network_not_allowed', $e->reason);
            $this->assertSame('eip155:8453', $e->network);
        }

        $this->assertSame([], $this->signed);
    }

    public function test_it_chooses_an_allowed_option_over_a_preferred_one_that_is_not(): void
    {
        $client = $this->client($this->autoPay('1000000', ['eip155:137']), new MockHandler([
            $this->x402Challenge([$this->option('10', 'eip155:8453'), $this->option('10', 'eip155:137')]),
            new Response(200, [], '{}'),
        ]));

        $client->get('/v1/paid');

        $this->assertSame('eip155:137', $this->signed[0]['network'] ?? null);
    }

    public function test_it_refuses_a_recipient_that_is_not_allowed(): void
    {
        $client = $this->client($this->autoPay('1000000', null, ['0x0000000000000000000000000000000000000002']), new MockHandler([$this->x402Challenge([$this->option('10')])]));

        try {
            $client->get('/v1/paid');
            $this->fail('A payment to a recipient that is not allowed was made.');
        } catch (PaymentPolicyViolationException $e) {
            $this->assertSame('pay_to_not_allowed', $e->reason);
            $this->assertSame(self::PAY_TO, $e->payTo);
        }

        $this->assertSame([], $this->signed);
    }

    public function test_an_allowed_evm_recipient_matches_in_any_letter_case(): void
    {
        $client = $this->client($this->autoPay('1000000', null, [strtolower(self::PAY_TO)]), new MockHandler([
            $this->x402Challenge([$this->option('10')]),
            new Response(200, [], '{}'),
        ]));

        $this->assertTrue($client->get('/v1/paid')->paid);
    }

    public function test_a_request_pays_at_most_once_even_when_the_retry_is_refused(): void
    {
        $client = $this->client($this->autoPay(), new MockHandler([
            $this->x402Challenge([$this->option('10')]),
            $this->x402Challenge([$this->option('10')]),
        ]));

        try {
            $client->get('/v1/paid');
            $this->fail('A refused retry was reported as paid.');
        } catch (PaymentFailedException) {
        }

        $this->assertCount(1, $this->signed);
    }

    public function test_mpp_uses_its_own_ceiling_in_cents(): void
    {
        $challenge = static fn (int $cents): Response => new Response(402, [
            'WWW-Authenticate' => 'Payment ' . rtrim(strtr(base64_encode((string) json_encode([
                'id' => 'ch_1', 'realm' => 'api.test', 'amount_cents' => $cents, 'currency' => 'USD', 'available_rails' => ['stripe'],
            ])), '+/', '-_'), '='),
        ]);
        $mpp = new AutoDetectHandler(new MppPaymentHandler());

        $atCeiling = $this->client(new PaymentConfig(baseUrl: 'https://api.test', autoPay: true, maxAmountCentsPerPayment: 500, allowedAssets: ['USD']), new MockHandler([$challenge(500), new Response(200, [], '{}')]), $mpp);
        $this->assertTrue($atCeiling->get('/v1/paid')->paid);

        $above = $this->client(new PaymentConfig(baseUrl: 'https://api.test', autoPay: true, maxAmountCentsPerPayment: 500, allowedAssets: ['USD']), new MockHandler([$challenge(501)]), $mpp);
        try {
            $above->get('/v1/paid');
            $this->fail('An MPP payment above the ceiling was made.');
        } catch (PaymentPolicyViolationException $e) {
            $this->assertSame('501', $e->amount);
            $this->assertSame('stripe', $e->network);
            $this->assertSame('api.test', $e->payTo);
        }
    }

    public function test_a_protocol_without_its_own_ceiling_pays_nothing(): void
    {
        // Only an x402 ceiling is set, so an MPP challenge is refused.
        $challenge = new Response(402, [
            'WWW-Authenticate' => 'Payment ' . rtrim(strtr(base64_encode((string) json_encode([
                'id' => 'ch_1', 'realm' => 'api.test', 'amount_cents' => 1, 'currency' => 'USD', 'available_rails' => ['stripe'],
            ])), '+/', '-_'), '='),
        ]);
        $client = $this->client($this->autoPay(), new MockHandler([$challenge]), new AutoDetectHandler(new MppPaymentHandler()));

        try {
            $client->get('/v1/paid');
            $this->fail('An MPP payment was made without an MPP ceiling.');
        } catch (PaymentPolicyViolationException $e) {
            $this->assertSame('no_ceiling', $e->reason);
        }
    }

    public function test_auto_pay_without_allowed_assets_is_refused(): void
    {
        // A ceiling in atomic units means nothing without knowing the token.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('allowedAssets');

        new ZeltaClient(new PaymentConfig(baseUrl: 'https://api.test', autoPay: true, maxAmountPerPayment: '1000000'), new X402PaymentHandler($this->signer()));
    }

    public function test_it_refuses_a_token_that_is_not_allowed_without_signing(): void
    {
        $option = $this->option('1000000');
        $option['asset'] = '0xWBTC';
        $client = $this->client($this->autoPay('1000000'), new MockHandler([$this->x402Challenge([$option])]));

        try {
            $client->get('/v1/paid');
            $this->fail('A payment in a token that is not allowed was made.');
        } catch (PaymentPolicyViolationException $e) {
            $this->assertSame('asset_not_allowed', $e->reason);
            $this->assertSame('0xWBTC', $e->asset);
        }

        $this->assertSame([], $this->signed);
    }

    public function test_it_signs_for_at_most_the_configured_validity(): void
    {
        $option = $this->option('10');
        $option['maxTimeoutSeconds'] = 86400;
        $client = $this->client($this->autoPay(), new MockHandler([$this->x402Challenge([$option]), new Response(200, [], '{}')]));

        $client->get('/v1/paid');

        $this->assertSame(300, $this->signed[0]['timeout'] ?? null);
    }

    public function test_mpp_refuses_a_currency_that_is_not_allowed(): void
    {
        $challenge = new Response(402, [
            'WWW-Authenticate' => 'Payment ' . rtrim(strtr(base64_encode((string) json_encode([
                'id' => 'ch_1', 'realm' => 'api.test', 'amount_cents' => 1, 'currency' => 'BTC', 'available_rails' => ['stripe'],
            ])), '+/', '-_'), '='),
        ]);
        $client = $this->client(new PaymentConfig(baseUrl: 'https://api.test', autoPay: true, maxAmountCentsPerPayment: 500, allowedAssets: ['USD']), new MockHandler([$challenge]), new AutoDetectHandler(new MppPaymentHandler()));

        $this->expectException(PaymentPolicyViolationException::class);
        $client->get('/v1/paid');
    }
}
