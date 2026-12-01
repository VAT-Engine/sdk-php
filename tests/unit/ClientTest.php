<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use VatEngine\Sdk\Client\Client;
use VatEngine\Sdk\Client\ClientException;
use VatEngine\Sdk\Client\Environment;
use VatEngine\Sdk\Client\ResilienceOptions;
use VatEngine\Sdk\Client\Scope;
use VatEngine\Sdk\Client\TrustedBinding;
use VatEngine\Sdk\Generated\OperationPolicy;
use VatEngine\Sdk\Transport\Failure;
use VatEngine\Sdk\Transport\Invocation;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\Transport;

final class ClientTest extends TestCase
{
    private const URL = 'https://qa.example.test/core';
    private const KEY = 'vat-synthetic-key';
    private const CONTEXT = 'ctx_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const TRACE = '00112233-4455-4677-8899-aabbccddeeff';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/ClientTestAdapter.php';
        require_once dirname(__DIR__) . '/support/replay-clock.php';
    }

    public function testDefaultSingleAttemptAndAllCatalogAuthenticationClasses(): void
    {
        $count = 0;
        foreach (OperationPolicy::OPERATIONS as $operation => $policy) {
            [$method, $path] = explode(' ', $operation, 2);
            $target = preg_replace('/\{[^}]+\}/', '1', $path);
            self::assertIsString($target);
            $adapter = new ClientTestAdapter([new Response(503, [], '')]);
            $client = new Client(self::transport($adapter), self::KEY);
            $this->error(
                $policy['behavior'] === 'mutation' ? 'unknown_outcome' : 'server_error',
                static fn () => $client->request($operation, new Request($method, $target)),
            );
            self::assertCount(1, $adapter->requests);
            self::assertSame(
                $policy['authentication'] === 'api_key' ? self::KEY : null,
                $adapter->requests[0]->headers()['x-api-key'] ?? null,
            );
            ++$count;
        }
        self::assertSame(55, $count);
    }

    /** @return iterable<string, array{string, Environment, Response}> */
    public static function deniedContexts(): iterable
    {
        yield 'different account' => [
            'context_mismatch',
            Environment::Operational,
            self::context(Scope::Full, 'ctx_' . str_repeat('b', 64)),
        ];
        yield 'different environment' => [
            'context_mismatch',
            Environment::Operational,
            self::context(Scope::Full, environment: Environment::Sandbox),
        ];
        yield 'same sandbox context, operational only operation' => [
            'context_environment',
            Environment::Sandbox,
            self::context(Scope::Full, environment: Environment::Sandbox),
        ];
        yield 'insufficient scope' => ['context_scope', Environment::Operational, self::context(Scope::ReadOnly)];
        yield 'malformed preflight envelope' => [
            'context_unverified', Environment::Operational, new Response(200, [], ''),
        ];
        yield 'actual preflight authentication error' => [
            'context_unverified', Environment::Operational, new Response(401, [], '{"error":"invalid_api_key"}'),
        ];
    }

    #[DataProvider('deniedContexts')]
    public function testFailedPreflightSendsZeroBusinessRequests(
        string $kind,
        Environment $expectedEnvironment,
        Response $response,
    ): void {
        $adapter = new ClientTestAdapter([$response]);
        $client = new Client(self::transport($adapter), self::KEY, self::binding($expectedEnvironment));
        $this->error($kind, static fn () => $client->request('POST /v1/supplies', new Request('POST', '/v1/supplies')));
        self::assertCount(1, $adapter->requests);
        self::assertSame('/v1/auth/context', $adapter->requests[0]->target());
        self::assertArrayNotHasKey('x-vat-expected-context', $adapter->requests[0]->headers());
    }

    public function testDestinationAndOperationConfusionFailBeforeNetwork(): void
    {
        $adapter = new ClientTestAdapter([]);
        $transport = self::transport($adapter);
        $this->error('context_destination', static fn () => new Client(
            $transport,
            self::KEY,
            new TrustedBinding('https://qa.example.test/wrong', self::CONTEXT, Environment::Operational),
        ));
        $client = new Client($transport, self::KEY);
        $this->error('invalid_operation', static fn () => $client->request(
            'GET /v1/transactions/{id}',
            new Request('GET', '/v1/transactions/%65xport'),
        ));
        $this->error('invalid_operation', static fn () => $client->request(
            'GET /health',
            new Request('GET', '/v1/auth/context'),
        ));
        $this->error('managed_header', static fn () => $client->request(
            'GET /health',
            new Request('GET', '/health', ['X-API-Key' => self::KEY]),
        ));
        self::assertSame([], $adapter->requests);
    }

    public function testInvalidOperationInputRemainsRedactedInArgumentTraces(): void
    {
        $adapter = new ClientTestAdapter([]);
        $client = new Client(self::transport($adapter), self::KEY);
        $operation = 'GET /health?invalid=' . self::KEY;
        $old = ini_set('zend.exception_ignore_args', '0');
        try {
            $client->request($operation, new Request('GET', '/health'));
            self::fail('An unknown operation was accepted.');
        } catch (ClientException $error) {
            self::assertSame('invalid_operation', $error->kind);
            self::assertStringNotContainsString(self::KEY, print_r($error->getTrace(), true));
            self::assertCount(0, $adapter->requests);
        } finally {
            if ($old !== false) {
                ini_set('zend.exception_ignore_args', $old);
            }
        }
    }

    public function testCredentialRotationAndLocalRevocationWithStrictScope(): void
    {
        $adapter = new ClientTestAdapter([
            self::context(Scope::ClassificationResolve), new Response(200, [], '{}'),
            self::context(Scope::ClassificationResolve), new Response(200, [], '{}'),
        ]);
        $client = new Client(self::transport($adapter), self::KEY, self::binding());
        $resolve = 'POST /v1/information/tax-class/resolve';
        [$method, $path] = explode(' ', $resolve, 2);
        $request = new Request($method, $path, body: '{}');
        $client->request($resolve, $request);
        $client->rotateApiKey('replacement-synthetic');
        $client->request($resolve, $request);
        $client->revokeApiKey();
        $this->error('credential_required', static fn () => $client->request($resolve, $request));
        self::assertCount(4, $adapter->requests);
        self::assertSame(
            [self::KEY, self::KEY, 'replacement-synthetic', 'replacement-synthetic'],
            array_map(static fn (Request $r): string => $r->headers()['x-api-key'], $adapter->requests),
        );
        foreach ([1, 3] as $index) {
            self::assertSame(self::CONTEXT, $adapter->requests[$index]->headers()['x-vat-expected-context']);
        }
    }

    public function testServerRejectionAndContradictorySuccessAreSeparate(): void
    {
        $adapter = new ClientTestAdapter([
            self::context(Scope::Full),
            new Response(403, ['x-request-id' => [self::TRACE]], '{"error":"auth_context_mismatch","detail":"secret"}'),
            self::context(Scope::Full), new Response(201, ['x-vat-environment' => ['sandbox']], '{}'),
        ]);
        $client = new Client(self::transport($adapter), self::KEY, self::binding());
        $send = static fn () => $client->request('POST /v1/supplies', new Request('POST', '/v1/supplies'));
        $denied = $this->error('authorization', $send);
        self::assertSame('auth_context_mismatch', $denied->serverCode());
        self::assertSame(self::TRACE, $denied->requestId());
        $unknown = $this->error('unknown_outcome', $send);
        self::assertSame('context_mismatch', $unknown->lastFailure);
        $this->error('context_invalidated', $send);
        self::assertCount(4, $adapter->requests);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function conditionalReplays(): iterable
    {
        yield 'calculation' => ['calculate-pinned-retry', 'POST /v1/vat/calculate', true];
        yield 'supply' => ['supply-replay', 'POST /v1/supplies', true];
        yield 'missing calculation key' => ['calculate-pinned-retry', 'POST /v1/vat/calculate', false];
        yield 'implicit supply countries' => ['supply-replay', 'POST /v1/supplies', false];
    }

    #[DataProvider('conditionalReplays')]
    public function testConditionalRetryUsesOriginalCredentialAndBytes(
        string $fixture,
        string $operation,
        bool $retry,
    ): void {
        $data = self::fixtureRequest($fixture);
        $headers = $data['headers'];
        unset($headers['X-API-Key']);
        if (!$retry) {
            unset($headers['Idempotency-Key']);
        }
        [$method, $path] = explode(' ', $operation, 2);
        $body = $data['body'];
        if ($retry && $fixture === 'supply-replay') {
            // Complete the test intent without changing the existing neutral corpus.
            $supply = json_decode($body, flags: JSON_THROW_ON_ERROR);
            $supply->event->supplier_establishment_country = 'DE';
            $supply->event->dispatch_country = 'DE';
            $body = json_encode($supply, JSON_THROW_ON_ERROR);
        }
        $request = new Request($method, $path, $headers, $body);
        $scope = str_contains($operation, 'calculate') ? Scope::CalculateOnly : Scope::Full;
        $adapter = new ClientTestAdapter([
            self::context($scope), Failure::Network, new Response(200, [], '{"result":"duplicate"}'),
        ]);
        $client = null;
        $client = new Client(
            self::transport($adapter),
            self::KEY,
            self::binding(),
            self::fast(),
            static function (array $event) use (&$client): void {
                if ($event['phase'] === 'retry') {
                    $client?->rotateApiKey('next-invocation');
                    throw new RuntimeException('An observer cannot interrupt this retry.');
                }
            },
        );
        $send = static fn () => $client->request($operation, $request);
        if ($retry) {
            self::assertSame(200, $send()->status);
            self::assertSame($adapter->requests[1], $adapter->requests[2]);
            self::assertSame(self::KEY, $adapter->requests[2]->headers()['x-api-key']);
            self::assertSame($body, $adapter->requests[2]->body());
        } else {
            $this->error('unknown_outcome', $send);
            self::assertCount(2, $adapter->requests);
        }
    }

    public function testClaimAndRegistrationAreCallerControlledAndDiagnosticsAreSanitized(): void
    {
        $token = '00112233-4455-4677-8899-000000000123';
        $sensitive = '{"claim_token":"\u0030' . substr($token, 1) . '"}';
        $adapter = new ClientTestAdapter([
            new Response(
                409,
                ['x-request-id' => [$token], 'retry-after' => ['2']],
                '{"error":"authorization_pending"}',
            ),
            new Response(503, [], '{"error":"' . self::KEY . '","detail":"' . $token . '"}'),
        ]);
        $client = new Client(self::transport($adapter), self::KEY, resilience: self::fast());
        $pending = $this->error('conflict', static fn () => $client->request(
            'POST /agent/auth/claim',
            new Request('POST', '/agent/auth/claim', body: $sensitive),
        ));
        self::assertSame('authorization_pending', $pending->serverCode());
        self::assertSame(2, $pending->retryAfterSeconds());
        self::assertNull($pending->requestId());
        self::assertStringNotContainsString($token, (string) $pending);
        $lost = $this->error('unknown_outcome', static fn () => $client->request(
            'POST /agent/auth',
            new Request('POST', '/agent/auth'),
        ));
        self::assertSame(self::KEY, $lost->serverCode());
        self::assertStringNotContainsString(self::KEY, print_r($client, true) . (string) $lost);
        self::assertCount(2, $adapter->requests);
        self::assertSame([], $adapter->requests[0]->headers());
        $this->expectException(\LogicException::class);
        serialize($client);
    }

    public function testGenericMutationNeverRetriesEvenWhenTransientRetryIsEnabled(): void
    {
        $detail = 'synthetic uncertain response detail';
        $body = json_encode(['error' => 'backend_timeout', 'detail' => $detail], JSON_THROW_ON_ERROR);
        $adapter = new ClientTestAdapter([new Response(503, [], $body)]);
        $client = new Client(self::transport($adapter), self::KEY, resilience: self::fast());
        $operation = 'PATCH /v1/tax-registrations/{id}';
        $request = new Request('PATCH', '/v1/tax-registrations/1', body: '{}');
        $failure = $this->error('unknown_outcome', static fn () => $client->request($operation, $request));
        self::assertSame('server_error', $failure->lastFailure);
        self::assertSame('backend_timeout', $failure->serverCode());
        self::assertSame($detail, $failure->serverDetail());
        self::assertStringNotContainsString($detail, (string) $failure . print_r($failure->getTrace(), true));
        self::assertCount(1, $adapter->requests);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function replayWindows(): iterable
    {
        $operations = [
            'calculation' => ['calculate-pinned-retry', 'POST /v1/vat/calculate'],
            'supply' => ['supply-replay', 'POST /v1/supplies'],
        ];
        foreach ($operations as $name => [$fixture, $operation]) {
            $cases = [
                'overlong wait', 'preflight cost', 'late diagnostic', 'late cancel poll', 'within window',
                'short logical deadline', 'first dispatch after replay cutoff',
            ];
            foreach ($cases as $case) {
                yield "$name $case" => [$fixture, $operation, $case];
            }
        }
    }

    #[DataProvider('replayWindows')]
    public function testMutationReplayWindow(string $fixture, string $operation, string $case): void
    {
        $data = self::fixtureRequest($fixture);
        $headers = $data['headers'];
        unset($headers['X-API-Key']);
        [$method, $path] = explode(' ', $operation, 2);
        $body = $data['body'];
        if ($fixture === 'supply-replay') {
            $supply = json_decode($body, flags: JSON_THROW_ON_ERROR);
            $supply->event->supplier_establishment_country = 'DE';
            $supply->event->dispatch_country = 'DE';
            $body = json_encode($supply, JSON_THROW_ON_ERROR);
        }
        $request = new Request($method, $path, $headers, $body);
        $adapter = new ClientTestAdapter([
            static function () use ($case): Response {
                if ($case === 'preflight cost' || $case === 'first dispatch after replay cutoff') {
                    $GLOBALS['vatEngineTestClockOffsetNs'] =
                        $case === 'preflight cost' ? 29_000_000_000 : 31_000_000_000;
                }

                return self::context(Scope::Full);
            },
            new Response(
                503,
                match ($case) {
                    'overlong wait' => ['retry-after' => ['31']],
                    'preflight cost', 'short logical deadline' => ['retry-after' => ['2']],
                    default => [],
                },
                '',
            ),
            new Response(200, [], '{"result":"duplicate"}'),
        ]);
        $lastAttempt = 0;
        $client = new Client(
            self::transport($adapter),
            self::KEY,
            self::binding(),
            self::fast(timeout: $case === 'short logical deadline' ? 1000 : 60_000),
            static function (array $event) use ($case, &$lastAttempt): void {
                if ($event['phase'] === 'attempt' && $event['attempt'] === 2) {
                    $lastAttempt = 2;
                    if ($case === 'late diagnostic' || $case === 'within window') {
                        $GLOBALS['vatEngineTestClockOffsetNs'] =
                            $case === 'late diagnostic' ? 30_000_000_000 : 29_000_000_000;
                    }
                }
            },
        );
        $cancel = static function () use ($case, &$lastAttempt): bool {
            if ($case === 'late cancel poll' && $lastAttempt === 2) {
                $GLOBALS['vatEngineTestClockOffsetNs'] = 30_000_000_000;
            }

            return false;
        };
        $send = static fn () => $client->request($operation, $request, $cancel);
        try {
            if ($case === 'within window') {
                self::assertSame(200, $send()->status);
                self::assertCount(3, $adapter->requests);
                self::assertSame($adapter->requests[1], $adapter->requests[2]);
            } else {
                $error = $this->error('unknown_outcome', $send);
                self::assertCount(2, $adapter->requests);
                if (in_array($case, ['overlong wait', 'preflight cost', 'short logical deadline'], true)) {
                    self::assertSame($case === 'overlong wait' ? 31 : 2, $error->retryAfterSeconds());
                    self::assertSame(0, $lastAttempt);
                } elseif ($case === 'first dispatch after replay cutoff') {
                    self::assertSame('server_error', $error->lastFailure);
                    self::assertSame(0, $lastAttempt);
                } else {
                    self::assertSame('deadline_exceeded', $error->lastFailure);
                }
            }
        } finally {
            unset($GLOBALS['vatEngineTestClockOffsetNs']);
        }
    }

    public function testReadRetryMayStartAfterTheMutationReplayWindow(): void
    {
        $adapter = new ClientTestAdapter([new Response(503, [], ''), new Response(200, [], '{}')]);
        $client = new Client(
            self::transport($adapter),
            resilience: self::fast(timeout: 60_000),
            diagnostic: static function (array $event): void {
                if ($event['phase'] === 'attempt' && $event['attempt'] === 2) {
                    $GLOBALS['vatEngineTestClockOffsetNs'] = 31_000_000_000;
                }
            },
        );
        try {
            self::assertSame(200, $client->request('GET /health', new Request('GET', '/health'))->status);
            self::assertCount(2, $adapter->requests);
        } finally {
            unset($GLOBALS['vatEngineTestClockOffsetNs']);
        }
    }

    public function testRetryAfterRetainsDeadlineBudgetAndNeverRetriesEarly(): void
    {
        $future = gmdate('D, d M Y H:i:s', time() + 5) . ' GMT';
        $adapter = new ClientTestAdapter([new Response(429, ['retry-after' => [$future, '2']], '')]);
        $client = new Client(self::transport($adapter), resilience: self::fast(timeout: 100));
        $error = $this->error(
            'rate_limit',
            static fn () => $client->request('GET /health', new Request('GET', '/health')),
        );
        self::assertGreaterThanOrEqual(2, $error->retryAfterSeconds());
        self::assertCount(1, $adapter->requests);
    }

    public function testOpenCircuitIsolatedByCredentialAndRecoveryProbeDoesNotRetry(): void
    {
        $adapter = new ClientTestAdapter([
            new Response(503, [], ''), new Response(503, [], ''), new Response(503, [], ''),
            new Response(200, [], ''), new Response(503, [], ''), new Response(200, [], ''),
        ]);
        $client = new Client(self::transport($adapter), self::KEY, resilience: self::fast(threshold: 1, cooldown: 30));
        $context = new Request('GET', '/v1/auth/context');
        $authenticated = static fn () => $client->request('GET /v1/auth/context', $context);
        $this->error('server_error', $authenticated);
        $this->error('circuit_open', $authenticated);
        $client->request('GET /health', new Request('GET', '/health'));
        // A public logical call can retry independently of the authenticated circuit.
        self::assertCount(4, $adapter->requests);
        usleep(40_000);
        $this->error('server_error', $authenticated);
        self::assertCount(5, $adapter->requests);
        $this->error('circuit_open', $authenticated);
        usleep(40_000);
        self::assertSame(200, $authenticated()->status);
        self::assertCount(6, $adapter->requests);
    }

    public function testPreflightAndBusinessDispatchShareOneDeadline(): void
    {
        $started = 0;
        $adapter = new ClientTestAdapter([
            static function (Invocation $invocation) use (&$started): Response {
                $started = $invocation->remainingMs();
                usleep(40_000);

                return self::context(Scope::ReadOnly);
            },
            static function (Invocation $invocation) use (&$started): Response {
                self::assertLessThanOrEqual($started - 30, $invocation->remainingMs());

                return new Response(429, ['retry-after' => ['1']], '');
            },
        ]);
        $client = new Client(self::transport($adapter), self::KEY, self::binding(), self::fast(timeout: 400));
        $this->error('rate_limit', static fn () => $client->request(
            'GET /v1/transactions',
            new Request('GET', '/v1/transactions'),
        ));
        self::assertCount(2, $adapter->requests);
    }

    public function testRevocationCancelsContinuationAndPreservesEarlierUncertainty(): void
    {
        $data = self::fixtureRequest('calculate-pinned-retry');
        $headers = $data['headers'];
        unset($headers['X-API-Key']);
        $request = new Request('POST', '/v1/vat/calculate', $headers, $data['body']);
        $adapter = new ClientTestAdapter([new Response(503, [], '')]);
        $client = null;
        $client = new Client(
            self::transport($adapter),
            self::KEY,
            resilience: self::fast(),
            diagnostic: static function (array $event) use (&$client): void {
                if ($event['phase'] === 'retry') {
                    $client?->revokeApiKey();
                }
            },
        );
        $send = static fn () => $client->request('POST /v1/vat/calculate', $request);
        $error = $this->error('unknown_outcome', $send);
        self::assertSame('cancelled', $error->lastFailure);
        self::assertCount(1, $adapter->requests);
        $this->error('credential_required', $send);
    }

    /** @param Closure(): mixed $send */
    private function error(string $kind, Closure $send): ClientException
    {
        try {
            $send();
            self::fail('Expected a typed client failure.');
        } catch (ClientException $error) {
            self::assertSame($kind, $error->kind);
            self::assertNull($error->getPrevious());

            return $error;
        }
    }

    private static function transport(ClientTestAdapter $adapter): Transport
    {
        return new Transport(self::URL, $adapter);
    }

    private static function binding(Environment $environment = Environment::Operational): TrustedBinding
    {
        return new TrustedBinding('https://QA.example.test:443/core/', self::CONTEXT, $environment);
    }

    private static function fast(int $timeout = 1000, int $threshold = 5, int $cooldown = 1000): ResilienceOptions
    {
        return new ResilienceOptions($timeout, 2, 1, 1, $threshold, $cooldown);
    }

    private static function context(
        Scope $scope,
        string $id = self::CONTEXT,
        Environment $environment = Environment::Operational,
    ): Response {
        return new Response(200, [
            'cache-control' => ['private, no-store'],
            'x-vat-environment' => [$environment->value],
            'content-type' => ['application/json; charset=utf-8'],
        ], json_encode([
            'context_id' => $id,
            'environment' => $environment->value,
            'scopes' => [$scope->value],
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array{headers: array<string, string>, body: string} */
    private static function fixtureRequest(string $case): array
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/contract/fixtures/cases.json');
        self::assertIsString($raw);
        $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $fixture) {
            if ($fixture['id'] === $case) {
                return $fixture['exchanges'][0]['request'];
            }
        }
        self::fail('Missing shared corpus fixture.');
    }
}
