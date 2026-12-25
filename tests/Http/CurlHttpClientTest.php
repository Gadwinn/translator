<?php

declare(strict_types=1);

namespace G\Translator\Tests\Http;

use G\Translator\Exception\Bridge\HttpTimeoutException;
use G\Translator\Exception\Bridge\HttpTransportException;
use G\Translator\Http\CurlHttpClient;
use G\Translator\Http\Enum\HttpMethod;
use G\Translator\Http\HttpRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests of `CurlHttpClient` against closed ports and a tiny local
 * server (`tests/Fixtures/http-server.php`): nothing leaves the machine.
 */
#[CoversClass(CurlHttpClient::class)]
final class CurlHttpClientTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static string $base = '';

    public static function setUpBeforeClass(): void
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'xdebug.mode=off', __DIR__ . '/../Fixtures/http-server.php'],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        self::$server = $process;
        self::$base = 'http://' . trim((string) fgets($pipes[1]));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
    }

    private static function get(string $url, int $timeout = 5): HttpRequest
    {
        return new HttpRequest(method: HttpMethod::GET, url: $url, timeoutSeconds: $timeout);
    }

    public function testHttpsOnlyByDefault(): void
    {
        $client = new CurlHttpClient();
        $request = new HttpRequest(
            method: HttpMethod::GET,
            url: 'http://api.example.com/echo',
        );

        $this->expectException(HttpTransportException::class);
        $client->send($request);
    }

    public function testAllowHttpFlagPermitsHttpUrls(): void
    {
        $client = new CurlHttpClient(allowHttp: true);
        // We expect this to fail at the transport layer (port 1 is
        // not bound), NOT at the URL validation step.
        $request = new HttpRequest(
            method: HttpMethod::GET,
            url: 'http://127.0.0.1:1/never-listened',
            timeoutSeconds: 1,
        );

        $this->expectException(HttpTransportException::class);
        $client->send($request);
    }

    public function testSendManyOnEmptyInputReturnsEmptyArray(): void
    {
        $client = new CurlHttpClient();
        self::assertSame([], $client->sendMany([]));
    }

    public function testHttpsUrlPassesValidationButFailsAtTransport(): void
    {
        // 127.0.0.1 with an HTTPS scheme: URL validation passes, but
        // the TLS handshake / connect fails. We just assert the
        // transport-level translation works.
        $client = new CurlHttpClient();
        $request = new HttpRequest(
            method: HttpMethod::GET,
            url: 'https://127.0.0.1:1/closed',
            timeoutSeconds: 1,
        );

        $this->expectException(HttpTransportException::class);
        $client->send($request);
    }

    public function testSendManyKeepsKeysAndOrder(): void
    {
        $requests = [];
        for ($i = 0; $i < 25; $i++) {
            $requests['k' . $i] = self::get(self::$base . '/' . $i);
        }
        $requests['error'] = self::get(self::$base . '/error');

        foreach ([1, 4, 50] as $maxConcurrency) {
            $responses = (new CurlHttpClient(allowHttp: true, maxConcurrency: $maxConcurrency))->sendMany($requests);

            self::assertSame(array_keys($requests), array_keys($responses));
            self::assertSame('/24', $responses['k24']->body);
            self::assertSame('/24', $responses['k24']->headers['x-path']);
            self::assertSame(500, $responses['error']->statusCode, 'an HTTP error is a response');
        }
    }

    public function testSendManyReportsEveryTransportError(): void
    {
        $client = new CurlHttpClient(allowHttp: true);
        try {
            $client->sendMany([
                'fine' => self::get(self::$base . '/ok'),
                'truncated' => self::get(self::$base . '/cut'),
                'closed' => self::get('http://127.0.0.1:1/', 2),
            ]);
            self::fail('A transport error must raise an exception.');
        } catch (HttpTransportException $e) {
            self::assertStringContainsString('2 request(s)', $e->getMessage());
            self::assertStringContainsString('[truncated]', $e->getMessage());
            self::assertStringContainsString('[closed]', $e->getMessage());
        }
    }

    public function testTimeoutHasItsOwnException(): void
    {
        $client = new CurlHttpClient(allowHttp: true);
        $request = self::get(self::$base . '/silent', 1);
        foreach ([fn () => $client->send($request), fn () => $client->sendMany([$request])] as $send) {
            try {
                $send();
                self::fail('The request must time out.');
            } catch (HttpTimeoutException $e) {
                self::assertStringContainsString('/silent', $e->getMessage());
            }
        }
    }

    public function testOtherSchemesAreAlwaysRefused(): void
    {
        $client = new CurlHttpClient(allowHttp: true);
        foreach (['file:///etc/hosts', 'ftp://127.0.0.1/x', 'gopher://127.0.0.1/', '127.0.0.1/x'] as $url) {
            try {
                $client->sendMany([self::get($url)]);
                self::fail($url);
            } catch (HttpTransportException $e) {
                self::assertStringContainsString('only HTTP(S)', $e->getMessage());
            }
        }
    }

    public function testHeaderWithALineBreakIsRefusedWithoutShowingItsValue(): void
    {
        $request = new HttpRequest(HttpMethod::POST, self::$base . '/', ['x-api-key' => "secret\n"], '{}');
        try {
            (new CurlHttpClient(allowHttp: true))->send($request);
            self::fail('The header must be refused.');
        } catch (HttpTransportException $e) {
            self::assertStringContainsString('x-api-key', $e->getMessage());
            self::assertStringNotContainsString('secret', $e->getMessage());
        }
    }
}
