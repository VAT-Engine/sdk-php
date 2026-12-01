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
    /** @return iterable<string, array{int, string, string, ?string}> */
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
                    yield $fixture['id'] . '-' . $index => [
                        $response['status'], $body, $decoded['error'], $decoded['detail'] ?? null,
                    ];
                }
            }
        }
    }

    #[DataProvider('sharedErrors')]
    public function testSharedErrorsPreserveCodeAndDetail(
        int $status,
        string $body,
        string $code,
        ?string $detail,
    ): void {
        $failure = HttpFailure::fromResponse(new Response($status, [], $body), new Request('GET', '/health'));
        self::assertSame($status, $failure->status);
        self::assertSame($code, $failure->serverCode());
        self::assertSame($detail, $failure->serverDetail());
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
        self::assertSame($detail, $failure->serverDetail());
        self::assertSame($id, $failure->requestId());
        self::assertSame(4, $failure->retryAfterSeconds());
        ob_start();
        var_dump($failure);
        $dump = ob_get_clean();
        self::assertIsString($dump);
        $implicit = $dump . print_r($failure, true) . var_export($failure, true) . (string) $failure
            . json_encode($failure, JSON_THROW_ON_ERROR) . print_r($failure->getTrace(), true);
        foreach ([$credential, $detail, $id, 'synthetic-claim'] as $secret) {
            self::assertStringNotContainsString($secret, $implicit);
        }
        $this->expectException(LogicException::class);
        serialize($failure);
    }

    /** @return iterable<string, array{mixed, ?string}> */
    public static function detailLimits(): iterable
    {
        yield 'exact UTF-8 byte limit' => [str_repeat('é', 512), str_repeat('é', 512)];
        yield 'one byte over' => [str_repeat('é', 512) . 'x', null];
        yield 'localized text' => ['Класифікація недоступна', 'Класифікація недоступна'];
        yield 'no coercion' => [123, null];
        yield 'object' => [['text' => 'example'], null];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
        yield 'new line' => ["first\nsecond", null];
        yield 'Unicode directional control' => ["prefix\u{202e}suffix", null];
    }

    #[DataProvider('detailLimits')]
    public function testDetailValidationIsIndependentOfErrorCode(mixed $value, ?string $expected): void
    {
        $body = json_encode(['error' => 'synthetic_error', 'detail' => $value], JSON_THROW_ON_ERROR);
        $failure = HttpFailure::fromResponse(new Response(429, [], $body), new Request('GET', '/health'));
        self::assertSame('rate_limit', $failure->kind);
        self::assertSame('synthetic_error', $failure->serverCode());
        self::assertSame($expected, $failure->serverDetail());
    }

    public function testDetailStaysRedactedFromEnabledExceptionArguments(): void
    {
        $old = ini_set('zend.exception_ignore_args', '0');
        self::assertNotFalse($old);
        $detail = 'synthetic trace-only server detail';
        try {
            $body = json_encode(['error' => 'synthetic_error', 'detail' => $detail], JSON_THROW_ON_ERROR);
            $failure = HttpFailure::fromResponse(new Response(503, [], $body), new Request('GET', '/health'));
            self::assertSame($detail, $failure->serverDetail());
            $trace = print_r($failure->getTrace(), true) . var_export($failure->getTrace(), true);
            self::assertStringContainsString('SensitiveParameterValue', $trace);
            self::assertStringNotContainsString($detail, $trace . (string) $failure);
        } finally {
            ini_set('zend.exception_ignore_args', $old);
        }
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function malformedFields(): iterable
    {
        yield 'non string code with usable detail' => [
            '{"error":{"code":"private"},"detail":"synthetic detail"}', 'synthetic detail',
        ];
        yield 'control' => ['{"error":"name\nsecond"}', null];
        yield 'oversized identifier' => [json_encode(['error' => str_repeat('a', 129)], JSON_THROW_ON_ERROR), null];
        yield 'oversized envelope' => ['{"error":"invalid_json","detail":"' . str_repeat('x', 16_384) . '"}', null];
        yield 'duplicate member' => ['{"error":"registration_closed","error":"authorization_pending"}', null];
        yield 'non JSON' => ['upstream unavailable', null];
        yield 'invalid UTF-8' => ["{\"detail\":\"\xff\"}", null];
        yield 'duplicate detail' => ['{"detail":"one","detail":"two"}', null];
    }

    #[DataProvider('malformedFields')]
    public function testMalformedServerFieldsDoNotBecomeErrorCodes(string $body, ?string $detail): void
    {
        $failure = HttpFailure::fromResponse(new Response(503, [], $body), new Request('GET', '/health'));
        self::assertSame('server_error', $failure->kind);
        self::assertNull($failure->serverCode());
        self::assertSame($detail, $failure->serverDetail());
    }
}
