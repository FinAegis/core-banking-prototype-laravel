<?php

namespace FinAegis\Tests;

use FinAegis\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * What the client puts on the wire: the full URL, including the /v2 prefix
 * of the base URL, and the request body.
 *
 * @covers \FinAegis\Client
 * @covers \FinAegis\Resources\BaseResource
 * @covers \FinAegis\Resources\Accounts
 * @covers \FinAegis\Resources\Baskets
 * @covers \FinAegis\Resources\GCU
 * @covers \FinAegis\Resources\Transfers
 * @covers \FinAegis\Models\BaseModel
 * @covers \FinAegis\Models\GCUInfo
 * @covers \FinAegis\Models\Transaction
 * @covers \FinAegis\Models\Transfer
 */
final class RequestsTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $sent = [];

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(array $options = [], ?Response $response = null): Client
    {
        $this->sent = [];
        $mock = new MockHandler([$response ?? self::ok()]);

        $handler = function (RequestInterface $request, array $options) use ($mock) {
            $this->sent[] = $request;

            return $mock($request, $options);
        };

        return new Client('test-key', $options + ['handler' => $handler, 'max_retries' => 0]);
    }

    private static function ok(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'data' => ['uuid' => 't-1', 'status' => 'completed'],
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        return json_decode((string) $this->sent[0]->getBody(), true);
    }

    public function testSandboxIsThePublicFinAegisDemo(): void
    {
        $client = $this->client(['environment' => 'sandbox']);

        $client->gcu->getComposition();

        self::assertSame('https://finaegis.org/api/v2/', $client->getBaseUri());
        self::assertSame('https://finaegis.org/api/v2/gcu/composition', (string) $this->sent[0]->getUri());
    }

    public function testProductionPathsKeepTheV2Prefix(): void
    {
        $client = $this->client();

        $client->transfers->get('t-1');

        self::assertSame('https://api.zelta.app/v2/transfers/t-1', (string) $this->sent[0]->getUri());
    }

    public function testACustomBaseUrlKeepsItsPathWithOrWithoutATrailingSlash(): void
    {
        foreach (['https://bank.example.test/api/v2', 'https://bank.example.test/api/v2/'] as $baseUrl) {
            $client = $this->client(['base_url' => $baseUrl]);

            $client->request('GET', '/accounts', ['query' => ['page' => 2]]);

            self::assertSame('https://bank.example.test/api/v2/accounts?page=2', (string) $this->sent[0]->getUri());
        }
    }

    public function testSendsTheSdkVersionInTheUserAgent(): void
    {
        $client = $this->client();

        $client->transfers->get('t-1');

        self::assertSame('FinAegis-PHP/'.Client::VERSION, $this->sent[0]->getHeaderLine('User-Agent'));
        self::assertSame('1.0.3', Client::VERSION);
    }

    public function testSendsADecimalStringAmountUnchanged(): void
    {
        $client = $this->client([], new Response(201, [], (string) json_encode(['data' => ['uuid' => 't-1']])));

        $client->transfers->create('acc-1', 'acc-2', '25.50', 'USD');

        self::assertSame('25.50', $this->body()['amount']);
    }

    public function testRefusesAnAmountThatIsNotADecimalNumber(): void
    {
        $client = $this->client();

        $this->expectException(\InvalidArgumentException::class);

        $client->accounts->deposit('acc-1', '1e3', 'USD');
    }

    public function testComposePostsToTheAccountBasketRoute(): void
    {
        $client = $this->client();

        $client->baskets->compose('acc-1', 'GCU', 1000);

        self::assertSame('POST', $this->sent[0]->getMethod());
        self::assertSame('https://api.zelta.app/v2/accounts/acc-1/baskets/compose', (string) $this->sent[0]->getUri());
        self::assertSame(['basket_code' => 'GCU', 'amount' => 1000], $this->body());
        self::assertNotSame('', $this->sent[0]->getHeaderLine('Idempotency-Key'));
    }

    public function testDecomposePostsToTheAccountBasketRoute(): void
    {
        $client = $this->client();

        $client->baskets->decompose('acc-1', 'GCU', 500, 'basket-key-000000000001');

        self::assertSame(
            'https://api.zelta.app/v2/accounts/acc-1/baskets/decompose',
            (string) $this->sent[0]->getUri()
        );
        self::assertSame(['basket_code' => 'GCU', 'amount' => 500], $this->body());
        self::assertSame('basket-key-000000000001', $this->sent[0]->getHeaderLine('Idempotency-Key'));
    }
}
