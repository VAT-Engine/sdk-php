<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use VatEngine\Sdk\Client\ClientException;
use VatEngine\Sdk\Client\Environment;
use VatEngine\Sdk\Client\ResilienceOptions;
use VatEngine\Sdk\Client\TrustedBinding;
use VatEngine\Sdk\Dto\AgentCredential;
use VatEngine\Sdk\Dto\CommittedSupplyReceipt;
use VatEngine\Sdk\Dto\SmeEligibilityResponse;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\VatClient;

final class CoreBehaviorTest extends TestCase
{
    private const DESTINATION = 'https://sdk.example.test';
    private const CONTEXT = 'ctx_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/ClientTestAdapter.php';
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function references(): iterable
    {
        foreach (self::corpus()['supplyReferenceCases'] as $case) {
            foreach (['external_order_id', 'external_line_id', 'external_event_id'] as $field) {
                if ($case['required'] || $field === 'external_event_id') {
                    yield $case['id'] . ':' . $field => [$case, $field];
                }
            }
        }
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('references')]
    public function testSharedReferenceCasesThroughCommit(array $case, string $field): void
    {
        $body = self::supply();
        if ($case['required'] && $field === 'external_event_id') {
            $body->event->event_type = 'refund';
            $body->original_supply_event_id = '00000000-0000-4000-8000-000000000001';
        }
        $input = isset($case['input']) ? $case['input'] : hex2bin($case['inputHex']);
        $body->event->{$field} = $input;
        $adapter = new ClientTestAdapter([self::response('supply-replay', 0)]);
        $client = self::client($adapter);
        if (!$case['valid']) {
            self::error('invalid_request', static fn () => $client->supplies()->commit($body));
            self::assertSame([], $adapter->requests);
            return;
        }

        $response = $client->supplies()->commit($body);
        self::assertInstanceOf(CommittedSupplyReceipt::class, $response->data);
        self::assertSame('9007199254740993', $response->data->getEventVersion());
        self::assertSame($input, $body->event->{$field});
        $sent = json_decode((string) $adapter->requests[0]->body(), flags: JSON_THROW_ON_ERROR);
        if ($case['normalized'] === '') {
            self::assertFalse(property_exists($sent->event, $field));
        } else {
            self::assertSame($case['normalized'], $sent->event->{$field});
            self::assertSame($case['utf8Bytes'], strlen($sent->event->{$field}));
        }
    }

    public function testSupplySaleAndCorrectionDependenciesRejectBeforeDispatch(): void
    {
        $adapter = new ClientTestAdapter([]);
        $client = self::client($adapter);
        $body = self::supply();
        $body->event->external_event_id = 'a correction reference';
        self::error('invalid_request', static fn () => $client->supplies()->commit($body));
        $body->event->event_type = 'refund';
        self::error('invalid_request', static fn () => $client->supplies()->commit($body));
        $body->original_supply_event_id = 'not-a-uuid';
        self::error('invalid_request', static fn () => $client->supplies()->commit($body));
        $body->original_supply_event_id = '00000000-0000-4000-8000-000000000001';
        $body->event->external_event_id = " \t\u{2003}";
        self::error('invalid_request', static fn () => $client->supplies()->commit($body));
        self::assertCount(0, $adapter->requests);
    }

    public function testSupplyPreparationDoesNotInvokeApplicationObjectHooks(): void
    {
        $adapter = new ClientTestAdapter([]);
        $client = self::client($adapter);
        $customObject = new class extends stdClass {
            public function __clone()
            {
                throw new \LogicException('An application clone hook ran during request preparation.');
            }
        };
        self::error('invalid_request', static fn () => $client->supplies()->commit($customObject));

        $body = self::supply();
        $body->event = $customObject;
        self::error('invalid_request', static fn () => $client->supplies()->commit($body));
        self::assertCount(0, $adapter->requests);
    }

    public function testSupplyNormalizationDoesNotWriteThroughPhpReferences(): void
    {
        $body = self::supply();
        $event = $body->event;
        $original = " \torder-reference ";
        $body->event =& $event;
        $event->external_order_id =& $original;
        $adapter = new ClientTestAdapter([self::response('supply-replay', 0)]);
        self::client($adapter)->supplies()->commit($body);

        self::assertSame(" \torder-reference ", $original);
        self::assertSame($event, $body->event);
        self::assertStringContainsString(
            '"external_order_id":"order-reference"',
            $adapter->requests[0]->body() ?? '',
        );
    }

    public function testWeakCallersAndInt64DownloadRoundTrip(): void
    {
        $adapter = new ClientTestAdapter([
            self::response('locked-export-int64-records'),
            self::response('json-archive-bytes'),
            self::response('json-archive-bytes'),
            self::response('json-archive-bytes'),
            self::response('json-archive-bytes'),
        ]);
        $client = self::client($adapter);
        $call = require __DIR__ . '/core-weak-call.php';
        foreach (['9223372036854775807', 9223372036854775808.0, 0, -1, false] as $input) {
            self::error('invalid_request', static fn () => $call($client, $input));
        }
        self::assertCount(0, $adapter->requests);
        $period = $client->reports()->listLockedUnionOssReturnPeriods()->data->getItems()[0];
        $ids = [41, 9007199254740991, 9007199254740993, PHP_INT_MAX];
        foreach ($period->getExports() as $index => $export) {
            self::assertSame($ids[$index], $export->getId());
            $result = $client->reports()->downloadLockedUnionOssExport($export->getId());
            self::assertSame(
                '/v1/reports/locked-return-periods/union-oss/exports/' . $ids[$index],
                $adapter->requests[$index + 1]->target(),
            );
            self::assertSame(self::response('json-archive-bytes')->body(), $result->data->bytes());
            self::assertSame(200, $result->status);
        }
    }

    public function testExactQueryEncodingAndScopeFailure(): void
    {
        $adapter = new ClientTestAdapter([self::response('customer-events-cursor-omitted'),
            self::response('supply-denial-scope')]);
        $client = self::client($adapter);
        $response = $client->customerVat()->listEvents(['pending_only' => false, 'cursor' => 'opaque+/= a']);
        self::assertFalse($response->data->has('next_cursor'));
        self::assertSame(
            '/v1/information/customer-vat/events?cursor=opaque%2B%2F%3D%20a&pending_only=false',
            $adapter->requests[0]->target(),
        );
        $failure = self::error('authorization', static fn () => $client->supplies()->commit(self::supply()));
        self::assertSame('insufficient_scope', $failure->serverCode());
    }

    public function testStrictRejectionAndSameRequestAssertion(): void
    {
        $binding = new TrustedBinding(self::DESTINATION, self::CONTEXT, Environment::Operational);
        $wrong = self::context('ctx_' . str_repeat('b', 64));
        $adapter = new ClientTestAdapter([$wrong]);
        $client = new VatClient('fixture-key', new Transport(self::DESTINATION, $adapter), $binding);
        self::error('context_mismatch', static fn () => $client->supplies()->commit(self::supply()));
        self::assertCount(1, $adapter->requests);
        self::assertSame('/v1/auth/context', $adapter->requests[0]->target());
        self::assertArrayNotHasKey('x-vat-expected-context', $adapter->requests[0]->headers());

        $adapter = new ClientTestAdapter([self::context(self::CONTEXT), self::response('supply-replay', 0)]);
        $client = new VatClient('fixture-key', new Transport(self::DESTINATION, $adapter), $binding);
        $client->supplies()->commit(self::supply());
        self::assertCount(2, $adapter->requests);
        self::assertSame(self::CONTEXT, $adapter->requests[1]->headers()['x-vat-expected-context']);
        self::assertSame('fixture-key', $adapter->requests[1]->headers()['x-api-key']);
    }

    public function testNormalizedBodyAndCredentialRemainFrozenAtReplay(): void
    {
        $body = self::supply();
        $body->event->external_order_id = " \u{2003}order-with-padding ";
        $body->event->supplier_establishment_country = 'DE';
        $body->event->dispatch_country = 'DE';
        $adapter = new ClientTestAdapter([new Response(503, [], ''), self::response('supply-replay', 1)]);
        $client = null;
        $client = new VatClient(
            'fixture-key',
            new Transport(self::DESTINATION, $adapter),
            resilience: new ResilienceOptions(maxAttempts: 2, baseDelayMs: 1, maxDelayMs: 1),
            diagnostic: static function (array $event) use (&$client, $body): void {
                if ($event['phase'] === 'retry') {
                    $client?->rotateApiKey('replacement-key');
                    $body->event->external_order_id = 'changed-after-dispatch';
                }
            },
        );
        $result = $client->supplies()->commit($body);
        self::assertSame(200, $result->status);
        self::assertCount(2, $adapter->requests);
        self::assertSame($adapter->requests[0], $adapter->requests[1]);
        $frozen = $adapter->requests[0]->body() ?? '';
        self::assertStringContainsString('"external_order_id":"order-with-padding"', $frozen);
        self::assertSame('fixture-key', $adapter->requests[1]->headers()['x-api-key']);
    }

    /** @return iterable<string, array{Response}> */
    public static function malformedSuccesses(): iterable
    {
        yield 'bad JSON' => [new Response(201, ['content-type' => ['application/json']], '{"broken":')];
        yield 'wrong schema' => [new Response(201, ['content-type' => ['application/json']], '{"id":3}')];
        yield 'unexpected status' => [new Response(204, [], '')];
        yield 'wrong media' => [new Response(201, ['content-type' => ['text/plain']], '{"id":3}')];
        yield 'duplicate media' => [
            new Response(201, ['content-type' => ['application/json', 'application/json']], '{}'),
        ];
    }

    #[DataProvider('malformedSuccesses')]
    public function testMalformedWriteSuccessIsUnknownAndNeverReplayed(Response $response): void
    {
        $adapter = new ClientTestAdapter([$response]);
        $client = new VatClient(
            'fixture-key',
            new Transport(self::DESTINATION, $adapter),
            resilience: new ResilienceOptions(maxAttempts: 2),
        );
        $error = self::error('unknown_outcome', static fn () => $client->supplies()->commit(self::supply()));
        self::assertSame('malformed_response', $error->lastFailure);
        self::assertSame($response->status, $error->status);
        self::assertCount(1, $adapter->requests);
    }

    public function testInformationalFutureEnumStaysOpaqueAndStrictMutationEnumsFailClosed(): void
    {
        $original = self::response('sme-decimal-null-and-omission');
        $informational = json_decode($original->body(), flags: JSON_THROW_ON_ERROR);
        $informational->eligibility_status = 'future-conclusion';
        $informational->future_addition = 'ignore this';
        $unknown = new Response(
            200,
            ['content-type' => ['application/json']],
            json_encode($informational, JSON_THROW_ON_ERROR),
        );
        $receipt = json_decode(self::response('supply-replay')->body(), flags: JSON_THROW_ON_ERROR);
        $receipt->result = 'future-result';
        $adapter = new ClientTestAdapter([
            $unknown,
            new Response(200, ['content-type' => ['application/json']], 'false'),
            new Response(201, ['content-type' => ['application/json']], json_encode($receipt, JSON_THROW_ON_ERROR)),
        ]);
        $client = self::client($adapter);
        $input = self::requestBody('sme-decimal-null-and-omission');
        $data = $client->sme()->checkEligibility($input)->data;
        self::assertInstanceOf(SmeEligibilityResponse::class, $data);
        self::assertSame('future-conclusion', $data->getEligibilityStatus());
        self::assertFalse($data->has('future_addition'));
        self::assertTrue($data->has('ecb_rate_eur'));
        self::assertNull($data->getEcbRateEur());
        self::assertFalse($data->has('ecb_rate_date'));
        self::assertFalse($data->getPolicy()->getOneNationalAnnualThreshold());
        self::error('malformed_response', static fn () => $client->system()->health());
        self::error('unknown_outcome', static fn () => $client->supplies()->commit(self::supply()));
    }

    public function testClaimRemainsExplicitAndSensitiveDataIsRedacted(): void
    {
        $adapter = new ClientTestAdapter([
            self::response('agent-claim', 0),
            self::response('agent-claim', 1),
            self::context(self::CONTEXT),
        ]);
        $client = self::client($adapter);
        $pending = self::error('conflict', static fn () => $client->auth()->claimAgentApiKey(
            self::requestBody('agent-claim'),
        ));
        self::assertSame('authorization_pending', $pending->serverCode());
        self::assertCount(1, $adapter->requests);
        $result = $client->auth()->claimAgentApiKey(self::requestBody('agent-claim'));
        self::assertInstanceOf(AgentCredential::class, $result->data);
        $apiKey = $result->data->getApiKey();
        self::assertNotSame('fixture-key', $apiKey);
        self::assertStringNotContainsString($apiKey, print_r($result, true));
        self::assertStringNotContainsString($apiKey, var_export($result, true));
        self::assertStringNotContainsString('fixture-key', var_export($client, true));
        self::assertStringNotContainsString('fixture-key', var_export($client->auth(), true));
        self::assertArrayNotHasKey('x-api-key', $adapter->requests[0]->headers());
        self::assertArrayNotHasKey('x-api-key', $adapter->requests[1]->headers());
        $client->auth()->getContext();
        self::assertSame('fixture-key', $adapter->requests[2]->headers()['x-api-key']);
    }

    public function testAuthContextRejectsContradictoryEnvironmentMetadata(): void
    {
        $body = self::context(self::CONTEXT)->body();
        $adapter = new ClientTestAdapter([
            new Response(200, ['content-type' => ['application/json'], 'x-vat-environment' => ['sandbox']], $body),
        ]);
        self::error('context_mismatch', static fn () => self::client($adapter)->auth()->getContext());
        self::assertCount(1, $adapter->requests);
    }

    private static function client(ClientTestAdapter $adapter): VatClient
    {
        return new VatClient('fixture-key', new Transport(self::DESTINATION, $adapter));
    }

    private static function context(string $id): Response
    {
        return new Response(200, [
            'content-type' => ['application/json'],
            'cache-control' => ['no-store'],
            'x-vat-environment' => ['production'],
        ], json_encode([
            'context_id' => $id,
            'environment' => 'production',
            'scopes' => ['full'],
        ], JSON_THROW_ON_ERROR));
    }

    /** @param Closure(): mixed $call */
    private static function error(string $kind, Closure $call): ClientException
    {
        try {
            $call();
        } catch (ClientException $error) {
            self::assertSame($kind, $error->kind);
            return $error;
        }
        self::fail('Expected a structured client failure.');
    }

    private static function supply(): stdClass
    {
        return self::requestBody('supply-replay');
    }

    private static function requestBody(string $id): stdClass
    {
        return json_decode(self::fixture($id)['exchanges'][0]['request']['body'], flags: JSON_THROW_ON_ERROR);
    }

    private static function response(string $id, int $step = 0): Response
    {
        $response = self::fixture($id)['exchanges'][$step]['response'];
        $headers = ['content-type' => [$response['media']]];
        foreach ($response['headers'] ?? [] as $name => $value) {
            $headers[strtolower($name)] = [$value];
        }
        $bytes = $response['body'] ?? (string) file_get_contents(
            dirname(__DIR__, 2) . '/contract/' . $response['bodyFile'],
        );
        return new Response($response['status'], $headers, $bytes);
    }

    /** @return array<string, mixed> */
    private static function fixture(string $id): array
    {
        foreach (self::corpus()['cases'] as $fixture) {
            if ($fixture['id'] === $id) {
                return $fixture;
            }
        }
        self::fail('Shared fixture is absent.');
    }

    /** @return array<string, mixed> */
    private static function corpus(): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/contract/fixtures/cases.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
