<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use VatEngine\Sdk\Transport\Adapter;
use VatEngine\Sdk\Transport\BaseUrl;
use VatEngine\Sdk\Transport\CurlAdapter;
use VatEngine\Sdk\Transport\Failure;
use VatEngine\Sdk\Transport\Invocation;
use VatEngine\Sdk\Transport\Options;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\Transport\TransportException;

final class TransportTest extends TestCase
{
    private static string $directory;
    private const API_KEY = 'synthetic-only-transport-key';
    private const BODY = '{"gross_amount":9007199254740993,"min":-9223372036854775808,"memo":"€"}';

    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/vat-sdk-tls-' . bin2hex(random_bytes(8));
        if (!mkdir(self::$directory, 0700)) {
            throw new RuntimeException('Cannot initialize synthetic certificate directory.');
        }
        foreach (['peer' => 'IP:127.0.0.1', 'other' => 'DNS:unrelated.invalid'] as $name => $san) {
            $process = proc_open([
                'openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
                '-subj', '/CN=SDK transport test', '-addext', 'subjectAltName=' . $san,
                '-keyout', self::$directory . '/' . $name . '.key', '-out', self::$directory . '/' . $name . '.pem',
            ], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            if ($process === false || proc_close($process) !== 0) {
                throw new RuntimeException('Cannot generate synthetic TLS certificate.');
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (glob(self::$directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir(self::$directory);
    }

    public function testExactRequestAndArtifactBytesThroughExplicitApplicationAdapter(): void
    {
        $artifact = "{ \"id\":9223372036854775807,\n\"name\":\"€\" }\r\n";
        $peer = $this->peer(self::reply(200, $artifact, "Content-Type: application/json\r\nX-Request-ID: qa-1\r\n"));
        try {
            $appAdapter = new class (new CurlAdapter(self::$directory . '/peer.pem')) implements Adapter {
                public int $calls = 0;

                public function __construct(private readonly CurlAdapter $delegate)
                {
                }

                public function isQualified(): bool
                {
                    return $this->delegate->isQualified();
                }

                public function send(Request $request, BaseUrl $baseUrl, Invocation $invocation): Response
                {
                    ++$this->calls;

                    return $this->delegate->send($request, $baseUrl, $invocation);
                }
            };
            $transport = new Transport($peer['url'] . '/core/', $appAdapter);
            $headers = [
                'X-API-Key' => self::API_KEY,
                'X-VAT-Expected-Context' => 'synthetic-context',
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'X-Source-ID' => 'synthetic',
                'Idempotency-Key' => 'synthetic-idempotency-key',
            ];
            $request = new Request('POST', '/v1/supplies?fixture=%E2%82%AC', $headers, self::BODY);
            $headers['X-API-Key'] = 'another-test-key';
            $response = $transport->send($request);
            self::assertSame($artifact, $response->body());
            self::assertSame(hash('sha256', $artifact), hash('sha256', $response->body()));
            self::assertSame('application/json', $response->contentType());
            self::assertSame('qa-1', $response->requestId());
            self::assertSame(1, $appAdapter->calls);
            $requests = $this->requests($peer);
            self::assertCount(1, $requests);
            self::assertSame('POST /core/v1/supplies?fixture=%E2%82%AC HTTP/1.1', $requests[0][0]);
            self::assertSame(self::API_KEY, $requests[0][1]['x-api-key']);
            self::assertSame('synthetic-context', $requests[0][1]['x-vat-expected-context']);
            self::assertSame('synthetic', $requests[0][1]['x-source-id']);
            self::assertSame('synthetic-idempotency-key', $requests[0][1]['idempotency-key']);
            self::assertArrayNotHasKey('expect', $requests[0][1]);
            self::assertSame(self::BODY, base64_decode($requests[0][2], true));
            self::assertStringNotContainsString(self::API_KEY, print_r($request, true));
            self::assertStringNotContainsString($artifact, print_r($response, true));
        } finally {
            $this->stop($peer);
        }
    }

    public function testRedirectDoesNotDispatchToAnotherPeer(): void
    {
        $target = $this->peer(self::reply(200, 'unexpected'));
        $source = $this->peer(self::reply(307, '', 'Location: ' . $target['url'] . "/capture\r\n"));
        try {
            $this->checkFailure(Failure::Redirect, true, fn () => $this->transport($source)->send($this->mutation()));
            self::assertCount(1, $this->requests($source));
            self::assertSame([], $this->requests($target));
        } finally {
            $this->stop($source);
            $this->stop($target);
        }
    }

    /** @return iterable<string, array{string, ?Failure, int}> */
    public static function mutationOutcomes(): iterable
    {
        yield 'lost acknowledgement' => ['', Failure::Network, 0];
        yield 'expectation rejected' => [self::reply(417, 'exact'), null, 417];
        yield 'misdirected' => [self::reply(421, 'exact'), null, 421];
        yield 'authentication challenge' => [
            self::reply(401, 'exact', "WWW-Authenticate: Basic realm=qa\r\n"),
            null,
            401,
        ];
        yield 'service unavailable' => [self::reply(503, 'exact', "Retry-After: 3\r\n"), null, 503];
        yield 'premature EOF' => ["HTTP/1.1 201 Created\r\nContent-Length: 100\r\n\r\nx", Failure::Incomplete, 0];
    }

    #[DataProvider('mutationOutcomes')]
    public function testMutationDoesNotReconnectAndReplay(string $reply, ?Failure $failure, int $status): void
    {
        $peer = $this->peer($reply);
        try {
            $send = fn (): Response => $this->transport($peer)->send($this->mutation());
            if ($failure !== null) {
                $this->checkFailure($failure, true, $send);
            } else {
                $response = $send();
                self::assertSame($status, $response->status);
                self::assertSame('exact', $response->body());
                if ($status === 503) {
                    self::assertSame(['3'], $response->header('Retry-After'));
                }
            }
            $requests = $this->requests($peer);
            self::assertCount(1, $requests);
            self::assertSame(self::BODY, base64_decode($requests[0][2], true));
        } finally {
            $this->stop($peer);
        }
    }

    public function testInvalidTlsAndHttpPeerNeverReceiveCredentials(): void
    {
        $wrongHost = $this->peer('', certificate: 'other');
        $untrusted = $this->peer('');
        $plain = $this->peer('', 'plain', certificate: null);
        try {
            $this->checkFailure(
                Failure::Tls,
                false,
                fn () => $this->transport($wrongHost, certificate: 'other')->send($this->mutation()),
            );
            $this->checkFailure(
                Failure::Tls,
                false,
                fn () => (new Transport($untrusted['url']))->send($this->mutation()),
            );
            $this->checkFailure(Failure::Tls, false, fn () => $this->transport($plain)->send($this->mutation()));
            $requests = $this->requests($plain);
            self::assertCount(1, $requests);
            self::assertSame('non-http', $requests[0][0]);
            $hello = base64_decode($requests[0][2], true);
            self::assertIsString($hello);
            self::assertStringNotContainsString(self::API_KEY, $hello);
            self::assertStringNotContainsString('POST /', $hello);
            self::assertSame([], $this->requests($wrongHost));
            self::assertSame([], $this->requests($untrusted));
        } finally {
            foreach ([$wrongHost, $untrusted, $plain] as $peer) {
                $this->stop($peer);
            }
        }
    }

    public function testConnectionAndOverallDeadlinesHaveSeparateBounds(): void
    {
        $connect = $this->peer('', 'connect-stall');
        $response = $this->peer('', 'response-stall');
        try {
            $start = hrtime(true);
            $this->checkFailure(
                Failure::Deadline,
                true,
                fn () => $this->transport($connect, new Options(connectTimeoutMs: 250, timeoutMs: 2_500))
                    ->send($this->mutation()),
            );
            self::assertLessThan(1.5, (hrtime(true) - $start) / 1e9);
            $start = hrtime(true);
            $this->checkFailure(
                Failure::Deadline,
                true,
                fn () => $this->transport($response, new Options(timeoutMs: 250))->send($this->mutation()),
            );
            self::assertLessThan(1.5, (hrtime(true) - $start) / 1e9);
            self::assertCount(1, $this->requests($response, 1));
        } finally {
            $this->stop($connect);
            $this->stop($response);
        }
    }

    public function testCooperativeCancellationBeforeAndAfterDispatch(): void
    {
        $peer = $this->peer('', 'response-stall');
        try {
            $transport = $this->transport($peer, new Options(timeoutMs: 4_000));
            $this->checkFailure(
                Failure::Cancelled,
                false,
                fn () => $transport->send($this->mutation(), static fn (): bool => true),
            );
            $isCancelled = static fn (): bool => fgets($peer['stdout']) !== false;
            $this->checkFailure(Failure::Cancelled, true, fn () => $transport->send($this->mutation(), $isCancelled));
            // The cancellation predicate consumes the one ledger record before returning true.
            self::assertSame([], $this->requests($peer));
        } finally {
            $this->stop($peer);
        }
    }

    public function testChunkedResponsePreservesBytesAndIgnoresTrailerMetadata(): void
    {
        $peer = $this->peer(
            "HTTP/1.1 100 Continue\r\nX-Request-ID: interim\r\n\r\n"
            . "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nContent-Type: text/csv\r\nX-Request-ID: final\r\n\r\n"
            . "5\r\na,b\r\n\r\n0\r\nX-Request-ID: trailer\r\n\r\n",
        );
        try {
            $response = $this->transport($peer)->send(new Request('GET', '/fixture'));
            self::assertSame("a,b\r\n", $response->body());
            self::assertSame('text/csv', $response->contentType());
            self::assertSame(['final'], $response->header('X-Request-ID'));
        } finally {
            $this->stop($peer);
        }
    }

    /** @return iterable<string, array{string, Options, Failure}> */
    public static function invalidResponses(): iterable
    {
        yield 'ambiguous framing' => [
            "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n",
            new Options(),
            Failure::Malformed,
        ];
        yield 'invalid status line' => ["not an HTTP response\r\n", new Options(), Failure::Malformed];
        yield 'folded header' => [
            self::reply(200, 'x', "X-Name: initial\r\n continuation\r\n"),
            new Options(),
            Failure::Malformed,
        ];
        yield 'no finite framing' => ["HTTP/1.1 200 OK\r\n\r\nbody", new Options(), Failure::Incomplete];
        yield 'missing chunk terminator' => [
            "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n1\r\nx\r\n",
            new Options(),
            Failure::Incomplete,
        ];
        yield 'oversized headers' => [
            self::reply(200, '', 'X-Data: ' . str_repeat('x', 1000) . "\r\n"),
            new Options(maxHeaderBytes: 512),
            Failure::HeaderLimit,
        ];
        yield 'oversized length' => [self::reply(200, '12345'), new Options(maxResponseBytes: 4), Failure::BodyLimit];
        yield 'oversized chunked response' => [
            "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\n12345\r\n0\r\n\r\n",
            new Options(maxResponseBytes: 4),
            Failure::BodyLimit,
        ];
        yield 'unsupported encoding' => [
            self::reply(200, 'x', "Content-Encoding: br\r\n"),
            new Options(allowGzip: true),
            Failure::Encoding,
        ];
        $gzip = gzencode(str_repeat('x', 2048));
        if ($gzip === false) {
            throw new RuntimeException('Cannot generate gzip fixture.');
        }
        yield 'gzip disabled by default' => [
            self::reply(200, $gzip, "Content-Encoding: gzip\r\n"),
            new Options(),
            Failure::Encoding,
        ];
        yield 'gzip decoded limit' => [
            self::reply(200, $gzip, "Content-Encoding: gzip\r\n"),
            new Options(maxResponseBytes: 1024, allowGzip: true),
            Failure::BodyLimit,
        ];
        yield 'truncated gzip trailer' => [
            self::reply(200, substr($gzip, 0, -2), "Content-Encoding: gzip\r\n"),
            new Options(allowGzip: true),
            Failure::Incomplete,
        ];
        yield 'multiple gzip members' => [
            self::reply(200, $gzip . $gzip, "Content-Encoding: gzip\r\n"),
            new Options(allowGzip: true),
            Failure::Encoding,
        ];
    }

    #[DataProvider('invalidResponses')]
    public function testResponseFramingAndBounds(string $reply, Options $options, Failure $failure): void
    {
        $peer = $this->peer($reply);
        try {
            $this->checkFailure(
                $failure,
                true,
                fn () => $this->transport($peer, $options)->send(new Request('GET', '/fixture')),
            );
        } finally {
            $this->stop($peer);
        }
    }

    public function testOptInSingleMemberGzip(): void
    {
        $body = "{ \"precision\": 9007199254740993 }\r\n";
        $gzip = gzencode($body);
        self::assertIsString($gzip);
        $peer = $this->peer(self::reply(200, $gzip, "Content-Encoding: gzip\r\n"));
        try {
            $response = $this->transport($peer, new Options(allowGzip: true))->send(new Request('GET', '/fixture'));
            self::assertSame($body, $response->body());
            self::assertSame(['gzip'], $response->header('content-encoding'));
        } finally {
            $this->stop($peer);
        }
    }

    public function testDestinationAndHeadersRejectUnsafeRepresentationsBeforeDispatch(): void
    {
        foreach (
            [
            'http://example.test', 'https://user:pass@example.test', 'https://example.test?query=x',
            'https://example.test:0', 'https://example.test:65536', 'https://127.1', 'https://0x7f000001',
            'https://2130706433', 'https://example.test./a', 'https://example.test/a//b',
            'https://example.test/a/%2e', 'https://example.test/a/../b', 'https://example.test/a\\b',
            ] as $url
        ) {
            $this->checkFailure(Failure::Configuration, false, static fn () => new Transport($url));
        }
        foreach (
            [
            'https://unrelated.invalid/x', '//unrelated.invalid/x', '/x/%2e%2e/y', '/%2fother',
            '/%5cother', '/%252e%252e/y', '/a#fragment', '/a?key=synthetic', '/a?x=%0d%0a',
            '/a?x=%FF', '/a?x=y+z', '/a?x=%', '/a?x=y&&z=',
            ] as $target
        ) {
            $this->checkFailure(Failure::Request, false, static fn () => new Request('GET', $target));
        }
        foreach (
            [
            ['Host' => 'wrong.invalid'], ['Authorization' => self::API_KEY], ['Expect' => '100-continue'],
            ['Transfer-Encoding' => 'chunked'], ['Content-Length' => '24'], ['x-api-key' => "bad\r\nsecret"],
            ['x-api-key' => 'bad', 'X-API-Key' => self::API_KEY], ['x-api-key' => ' begins-with-space'],
            ] as $headers
        ) {
            $this->checkFailure(Failure::Request, false, static fn () => new Request('GET', '/fixture', $headers));
        }
        $this->checkFailure(Failure::Request, false, static fn () => (new Transport())->send(
            new Request('GET', '/fixture?name=' . self::API_KEY, ['X-API-Key' => self::API_KEY]),
        ));
        self::assertSame(
            'https://api.vat-engine.app/prefix/health',
            (new BaseUrl('HTTPS://API.VAT-ENGINE.APP:443/prefix/'))->resolve(new Request('GET', '/health')),
        );
    }

    public function testProxyEnvironmentCannotRedirectCredentialedRequest(): void
    {
        $service = $this->peer(self::reply(200, 'direct'));
        $proxy = $this->peer('', 'plain', certificate: null);
        $saved = ['https_proxy' => getenv('https_proxy'), 'no_proxy' => getenv('no_proxy')];
        try {
            putenv('https_proxy=' . str_replace('https://', 'http://', $proxy['url']));
            putenv('no_proxy=');
            self::assertSame('direct', $this->transport($service)->send($this->mutation())->body());
            self::assertCount(1, $this->requests($service));
            self::assertSame([], $this->requests($proxy));
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
            $this->stop($service);
            $this->stop($proxy);
        }
    }

    public function testBodylessResponsesAndBinaryDownload(): void
    {
        $binary = "\x00\xff\x82\r\n";
        $replies = [
            204 => ["HTTP/1.1 204 No Content\r\n\r\n", ''],
            304 => ["HTTP/1.1 304 Not Modified\r\nContent-Length: 8192\r\n\r\n", ''],
            200 => [self::reply(200, $binary, "Content-Type: application/octet-stream\r\n"), $binary],
        ];
        foreach ($replies as $status => [$reply, $expected]) {
            $peer = $this->peer($reply);
            try {
                $response = $this->transport($peer)->send(new Request('GET', '/fixture'));
                self::assertSame($status, $response->status);
                self::assertSame($expected, $response->body());
            } finally {
                $this->stop($peer);
            }
        }
    }

    public function testQualifiedAdapterCannotEnterAfterLastCancellationPoll(): void
    {
        $adapter = new class implements Adapter {
            public bool $arm = false;
            public bool $cancel = false;
            public int $calls = 0;

            public function isQualified(): bool
            {
                $this->cancel = $this->arm;

                return true;
            }

            public function send(Request $request, BaseUrl $baseUrl, Invocation $invocation): Response
            {
                ++$this->calls;

                return new Response(200, [], '');
            }
        };
        $transport = new Transport(adapter: $adapter);
        $adapter->arm = true;
        try {
            $transport->send(new Request('GET', '/health'), static fn (): bool => $adapter->cancel);
            self::fail('Cancellation during adapter qualification did not stop dispatch.');
        } catch (TransportException $error) {
            self::assertSame(Failure::Cancelled, $error->failure);
            self::assertFalse($error->adapterEntered);
            self::assertSame(0, $adapter->calls);
        }
    }

    public function testUnqualifiedAdapterAndThrownDiagnosticsFailClosed(): void
    {
        $appAdapter = new class implements Adapter {
            public bool $qualify = false;
            public int $calls = 0;

            public function isQualified(): bool
            {
                return $this->qualify;
            }

            public function send(Request $request, BaseUrl $baseUrl, Invocation $invocation): Response
            {
                ++$this->calls;
                throw new RuntimeException($request->headers()['x-api-key']);
            }
        };
        $this->checkFailure(Failure::Configuration, false, static fn () => new Transport(adapter: $appAdapter));
        self::assertSame(0, $appAdapter->calls);
        $appAdapter->qualify = true;
        $transport = new Transport(adapter: $appAdapter);
        $appAdapter->qualify = false;
        $this->checkFailure(Failure::Configuration, false, fn () => $transport->send($this->mutation()));
        self::assertSame(0, $appAdapter->calls);
        $appAdapter->qualify = true;
        $this->checkFailure(Failure::Adapter, true, fn () => $transport->send($this->mutation()));
        self::assertSame(1, $appAdapter->calls);
    }

    private function mutation(): Request
    {
        return new Request('POST', '/v1/supplies', ['X-API-Key' => self::API_KEY], self::BODY);
    }

    /** @param Closure(): mixed $send */
    private function checkFailure(Failure $failure, bool $possiblyDispatched, Closure $send): void
    {
        try {
            $send();
            self::fail('Expected a typed transport failure.');
        } catch (TransportException $error) {
            self::assertSame($failure, $error->failure);
            self::assertSame($possiblyDispatched, $error->possiblyDispatched);
            self::assertNull($error->getPrevious());
            self::assertStringNotContainsString(self::API_KEY, (string) $error);
            self::assertStringNotContainsString(self::BODY, (string) $error);
        }
    }

    private static function reply(int $status, string $body, string $headers = ''): string
    {
        return "HTTP/1.1 $status Test\r\nContent-Length: " . strlen($body) . "\r\n" . $headers . "\r\n" . $body;
    }

    /** @return array{url: string, stdout: resource, process: resource} */
    private function peer(string $reply, string $mode = 'reply', ?string $certificate = 'peer'): array
    {
        $settings = ['reply' => base64_encode($reply), 'mode' => $mode];
        if ($certificate !== null) {
            $settings['certificate'] = self::$directory . '/' . $certificate . '.pem';
            $settings['key'] = self::$directory . '/' . $certificate . '.key';
        }
        $script = dirname(__DIR__) . '/support/http-peer.php';
        $process = proc_open([
            PHP_BINARY, $script, base64_encode(json_encode($settings, JSON_THROW_ON_ERROR)),
        ], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = $pipes[1];
        stream_set_timeout($stdout, 5);
        $address = fgets($stdout);
        self::assertIsString($address);
        self::assertMatchesRegularExpression('/^127\.0\.0\.1:[0-9]+$/', trim($address));
        stream_set_blocking($stdout, false);

        return ['url' => 'https://' . trim($address), 'stdout' => $stdout, 'process' => $process];
    }

    /** @param array{url: string} $peer */
    private function transport(array $peer, ?Options $options = null, string $certificate = 'peer'): Transport
    {
        return new Transport($peer['url'], new CurlAdapter(self::$directory . '/' . $certificate . '.pem'), $options);
    }

    /**
     * @param array{stdout: resource} $peer
     * @return list<array{string, array<string, string>, string}>
     */
    private function requests(array $peer, ?int $count = null): array
    {
        $results = [];
        $deadline = hrtime(true) + 5_000_000_000;
        while (hrtime(true) < $deadline && !feof($peer['stdout'])) {
            $line = fgets($peer['stdout']);
            if ($line === false) {
                usleep(5_000);
                continue;
            }
            /** @var array{string, array<string, string>, string} $request */
            $request = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $results[] = $request;
            if ($count === count($results)) {
                break;
            }
        }

        return $results;
    }

    /** @param array{stdout: resource, process: resource} $peer */
    private function stop(array $peer): void
    {
        fclose($peer['stdout']);
        proc_terminate($peer['process']);
        proc_close($peer['process']);
    }
}
