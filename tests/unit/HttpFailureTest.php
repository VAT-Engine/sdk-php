<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Tests;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VatEngine\Sdk\Client\HttpFailure;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;

final class HttpFailureTest extends TestCase
{
    /** @return iterable<string, array{int, string, string}> */
    public static function sharedErrors(): iterable
    {
        $file = file_get_contents(dirname(__DIR__, 2) . '/contract/fixtures/cases.json');
        self::assertIsString($file);
        $corpus = json_decode($file, true, flags: JSON_THROW_ON_ERROR);
        foreach ($corpus['cases'] as $fixture) {
            foreach ($fixture['exchanges'] as $index => $exchange) {
                $response = $exchange['response'];
                $body = $response['body'] ?? null;
                if ($response['status'] < 400 || !is_string($body)) {
                    continue;
                }
                $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
                if (is_string($decoded['error'] ?? null)) {
                    yield $fixture['id'] . '-' . $index => [$response['status'], $body, $decoded['error']];
                }
            }
        }
    }

    #[DataProvider('sharedErrors')]
    public function testEverySharedErrorExchangePreservesItsExactCode(int $status, string $body, string $code): void
    {
        $failure = HttpFailure::fromResponse(new Response($status, [], $body), new Request('GET', '/health'));
        self::assertSame($status, $failure->status);
        self::assertSame($code, $failure->serverCode());
    }

    public function testEveryPublishedErrorExampleSurvivesBoundedValidation(): void
    {
        $spec = file_get_contents(dirname(__DIR__, 2) . '/contract/openapi.yaml');
        self::assertIsString($spec);
        preg_match_all('/^ +error: ([a-z][a-z0-9_]*)$/m', $spec, $matches);
        $identifiers = array_unique($matches[1]);
        self::assertGreaterThan(15, count($identifiers));
        foreach ($identifiers as $code) {
            $body = json_encode(['error' => $code, 'detail' => 'example'], JSON_THROW_ON_ERROR);
            $failure = HttpFailure::fromResponse(new Response(400, [], $body), new Request('GET', '/health'));
            self::assertSame($code, $failure->serverCode());
        }
    }

    public function testServerFieldsAreExplicitAndOutOfDefaultOutput(): void
    {
        $credential = 'synthetic-echoed-credential';
        $id = '00112233-4455-4677-8899-aabbccddeeff';
        $detail = 'synthetic private detail';
        $body = json_encode([
            'error' => $credential, 'detail' => $detail, 'unexpected' => ['token' => $credential],
        ], JSON_THROW_ON_ERROR);
        $failure = HttpFailure::fromResponse(
            new Response(409, ['x-request-id' => [$id], 'retry-after' => ['4']], $body),
            new Request('POST', '/agent/auth/claim', body: '{"claim_token":"synthetic-claim"}'),
        );
        self::assertSame($credential, $failure->serverCode());
        self::assertSame($id, $failure->requestId());
        self::assertSame(4, $failure->retryAfterSeconds());
        ob_start();
        var_dump($failure);
        $dump = ob_get_clean();
        self::assertIsString($dump);
        $implicit = $dump . print_r($failure, true) . var_export($failure, true) . (string) $failure
            . json_encode($failure, JSON_THROW_ON_ERROR);
        foreach ([$credential, $detail, $id, 'synthetic-claim'] as $secret) {
            self::assertStringNotContainsString($secret, $implicit);
        }
        $this->expectException(LogicException::class);
        serialize($failure);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedFields(): iterable
    {
        yield 'non string' => ['{"error":{"code":"private"},"detail":"unexpected"}'];
        yield 'control' => ['{"error":"name\nsecond"}'];
        yield 'oversized identifier' => [json_encode(['error' => str_repeat('a', 129)], JSON_THROW_ON_ERROR)];
        yield 'oversized envelope' => ['{"error":"invalid_json","detail":"' . str_repeat('x', 16_384) . '"}'];
        yield 'duplicate member' => ['{"error":"registration_closed","error":"authorization_pending"}'];
        yield 'non JSON' => ['upstream unavailable'];
    }

    #[DataProvider('malformedFields')]
    public function testMalformedServerFieldsDoNotBecomeErrorCodes(string $body): void
    {
        $failure = HttpFailure::fromResponse(new Response(503, [], $body), new Request('GET', '/health'));
        self::assertSame('server_error', $failure->kind);
        self::assertNull($failure->serverCode());
    }
}
