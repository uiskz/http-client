<?php
declare(strict_types=1);

namespace Uiskz\HttpClient\Tests;

use PHPUnit\Framework\TestCase;
use Uiskz\HttpClient\Client;
use Uiskz\HttpClient\Response;

final class ClientTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static string $baseUrl = '';

    public static function setUpBeforeClass(): void
    {
        $port = self::freePort();
        self::$baseUrl = 'http://127.0.0.1:' . $port;
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/fixtures/server.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            usleep(100000);
        }
        self::fail('The test server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    public function testListenerGetsEveryRequestWithItsContext(): void
    {
        $calls = [];
        $client = (new Client())->onExchange(static function (Response $response, array $context) use (&$calls): void {
            $calls[] = [$response, $context];
        });

        $response = $client->sendRequest(self::$baseUrl . '/api/order', [
            'method' => 'post',
            'json' => ['pax' => 'IVANOV'],
            'headers' => ['Authorization' => 'Bearer secret-token'],
        ], ['operation' => 'OrderCreate', 'attributes' => ['pnr' => 'ABC123']]);

        $this->assertCount(1, $calls);
        $this->assertSame($response, $calls[0][0]);
        $this->assertSame(['operation' => 'OrderCreate', 'attributes' => ['pnr' => 'ABC123']], $calls[0][1]);
        $this->assertSame(200, $response->code);
        $this->assertSame('POST', $response->method);
        $this->assertSame('{"pax":"IVANOV"}', $response->requestBody);
        $this->assertSame('Bearer secret-token', $response->requestHeaders['Authorization'], 'as sent: masking is the listener\'s');
        $this->assertSame('application/json; charset=utf-8', $response->requestHeaders['Content-Type']);
    }

    public function testResponseCarriesTheRequest(): void
    {
        $response = (new Client())->sendRequest(self::$baseUrl . '/api/x', ['method' => 'put', 'body' => 'a=1']);

        $this->assertSame(self::$baseUrl . '/api/x', $response->url);
        $this->assertSame('PUT', $response->method);
        $this->assertSame('a=1', $response->requestBody);
        $this->assertSame(3, $response->requestHeaders['Content-Length']);
        $this->assertGreaterThan(0, $response->durationMs);
        $this->assertSame(
            ['method' => 'PUT', 'path' => '/api/x', 'body' => 'a=1', 'host' => parse_url(self::$baseUrl, PHP_URL_HOST) . ':' . parse_url(self::$baseUrl, PHP_URL_PORT)],
            json_decode($response->body, true)
        );
    }

    /** The deprecated getters keep working until 2.0: they give what the Response carries. */
    public function testDeprecatedLastGettersMatchTheResponse(): void
    {
        $client = new Client();
        $response = $client->sendRequest(self::$baseUrl . '/api/x', ['method' => 'post', 'body' => 'a=1']);

        $this->assertSame('a=1', $client->getLastRequest());
        $this->assertSame($response->requestHeaders, $client->getLastRequestHeaders());
        $this->assertSame($response->body, $client->getLastResponse());
        $this->assertSame($response->headers, $client->getLastResponseHeaders());
        $this->assertSame('application/json', $client->getLastResponseHeaders()['Content-Type']);
    }

    public function testGetWithoutMethod(): void
    {
        $response = (new Client())->sendRequest(self::$baseUrl . '/api/search?q=1', []);

        $this->assertSame('GET', $response->method);
        $this->assertSame('', $response->requestBody);
    }

    public function testListenerGetsTransportErrors(): void
    {
        $calls = [];
        $client = (new Client())->onExchange(static function (Response $response) use (&$calls): void {
            $calls[] = $response;
        });

        $response = $client->sendRequest('http://127.0.0.1:' . self::freePort() . '/x', ['timeout' => 1]);

        $this->assertNotSame('', $response->error);
        $this->assertSame(0, $response->code);
        $this->assertSame([$response], $calls);
    }

    public function testResolvePinsTheConnectionToTheGivenAddress(): void
    {
        $port = (int)parse_url(self::$baseUrl, PHP_URL_PORT);

        $response = (new Client())->sendRequest('http://hook.invalid:' . $port . '/api/hook', [
            'method' => 'post',
            'body' => '{}',
            'resolve' => ['hook.invalid:' . $port . ':127.0.0.1'],
        ]);

        $this->assertSame('', $response->error);
        $this->assertSame(200, $response->code);
        $this->assertSame('hook.invalid:' . $port, json_decode($response->body, true)['host'], 'the host stays the one of the URL');
    }

    public function testRedirectIsTheResponse(): void
    {
        $response = (new Client())->sendRequest(self::$baseUrl . '/redirect', []);

        $this->assertSame(302, $response->code);
        $this->assertSame('/api/redirected', $response->getHeader('Location'));
    }

    public function testRequestTimeoutEndsTheRequest(): void
    {
        $response = (new Client())->sendRequest(self::$baseUrl . '/sleep/2', ['request_timeout' => 1]);

        $this->assertSame(0, $response->code);
        $this->assertNotSame('', $response->error);
        $this->assertLessThan(1900, $response->durationMs);
    }

    public function testMultiRequestCallsTheListenerForEveryRequest(): void
    {
        $calls = [];
        $client = (new Client())->onExchange(static function (Response $response, array $context) use (&$calls): void {
            $calls[$response->url] = [$response, $context];
        });

        $responses = $client->sendMultiRequest([
            ['url' => self::$baseUrl . '/a', 'json' => ['n' => 1], 'context' => ['operation' => 'SearchA']],
            ['url' => self::$baseUrl . '/b', 'json' => ['n' => 2]],
        ], ['X-Api-Key' => 'k']);

        $this->assertCount(2, $responses);
        $this->assertCount(2, $calls);
        [$a, $contextA] = $calls[self::$baseUrl . '/a'];
        [$b, $contextB] = $calls[self::$baseUrl . '/b'];
        $this->assertSame(['operation' => 'SearchA'], $contextA);
        $this->assertSame([], $contextB);
        $this->assertSame('POST', $a->method);
        $this->assertSame('{"n":1}', $a->requestBody);
        $this->assertSame('k', $a->requestHeaders['X-Api-Key']);
        $this->assertSame(200, $b->code);
        $this->assertGreaterThan(0, $b->durationMs);
        $this->assertStringContainsString('"body":"{\\"n\\":2}"', $b->body);
    }

    public function testListenerThatThrowsDoesNotFailTheRequest(): void
    {
        $client = (new Client())->onExchange(static function (): void {
            throw new \RuntimeException('disk full');
        });

        $response = $client->sendRequest(self::$baseUrl . '/x', []);

        $this->assertSame(200, $response->code);
    }

    public function testListenerCanBeRemoved(): void
    {
        $calls = 0;
        $client = (new Client())->onExchange(static function () use (&$calls): void {
            $calls++;
        });
        $client->onExchange(null);

        $client->sendRequest(self::$baseUrl . '/x', []);

        $this->assertSame(0, $calls);
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr((string)stream_socket_get_name($socket, false), strrpos((string)stream_socket_get_name($socket, false), ':') + 1);
        fclose($socket);

        return $port;
    }
}
