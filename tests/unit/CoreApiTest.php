<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;
use VatEngine\Sdk\ApiResponse;
use VatEngine\Sdk\Client\ClientException;
use VatEngine\Sdk\Download;
use VatEngine\Sdk\Dto\Record;
use VatEngine\Sdk\Generated\Schema;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\VatClient;

final class CoreApiTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/ClientTestAdapter.php';
    }

    /** @return iterable<string, array{string, string, string, array<string, mixed>, int, string}> */
    public static function successes(): iterable
    {
        $modules = self::jsonFile('contract/modules.json')['modules'];
        $methods = self::jsonFile('scripts/core-methods.json');
        $catalog = self::jsonFile('contract/operations.json')['operations'];
        foreach ($modules as $module => $operations) {
            foreach ($operations as $operation) {
                foreach ($catalog[$operation]['responses'] as $status => $response) {
                    if ($status < 200 || $status >= 300) {
                        continue;
                    }
                    foreach (array_keys($response['media']) as $media) {
                        yield "$operation $status $media" =>
                            [$module, $methods[$operation], $operation, $catalog[$operation], $status, $media];
                    }
                }
            }
        }
    }

    /** @param array<string, mixed> $record */
    #[DataProvider('successes')]
    public function testEachOperationAndSuccessRepresentation(
        string $module,
        string $method,
        string $operation,
        array $record,
        int $status,
        string $media,
    ): void {
        [$arguments, $target, $requestHeaders, $body] = self::input($operation, $record, $media);
        $schema = explode(';', $media, 2)[0] === 'application/json'
            ? Schema::DEFINITIONS["$operation response $status"] ?? null
            : null;
        $output = $schema === null ? null : self::sample($schema);
        $export = isset($record['responses'][$status]['headers']['Content-Disposition']);
        $bytes = $schema === null ? "original,bytes\r\n" : json_encode($output, JSON_THROW_ON_ERROR);
        if ($export && $schema !== null) {
            $bytes = json_encode($output, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
        }
        $adapter = new ClientTestAdapter([
            new Response($status, ['content-type' => [$media], 'x-request-id' => ['case-id']], $bytes),
        ]);
        $client = new VatClient('fixture-key', new Transport(adapter: $adapter));
        $response = $client->{$module}()->{$method}(...$arguments);
        self::assertInstanceOf(ApiResponse::class, $response);
        self::assertCount(1, $adapter->requests);
        $sent = $adapter->requests[0];
        self::assertSame(explode(' ', $operation, 2)[0], $sent->method);
        self::assertSame($target, $sent->target());
        $headers = ['accept' => self::acceptedMedia($record, $status, $media), ...$requestHeaders];
        if ($body !== null) {
            $headers['content-type'] = 'application/json';
        }
        if ($record['authentication'] === 'api_key') {
            $headers['x-api-key'] = 'fixture-key';
        }
        $actualHeaders = $sent->headers();
        ksort($headers);
        ksort($actualHeaders);
        self::assertSame($headers, $actualHeaders);
        self::assertSame($body, $sent->body());
        self::assertSame($status, $response->status);
        self::assertSame(explode(';', $media, 2)[0], $response->mediaType);
        self::assertSame('case-id', $response->requestId());
        self::assertSame([$media], $response->header('Content-Type'));
        if ($export) {
            $download = $response->prepareDownload(hash('sha256', $bytes), strlen($bytes));
            self::assertSame($bytes, $download->bytes());
        }
        if ($schema === null) {
            self::assertInstanceOf(Download::class, $response->data);
            self::assertSame($bytes, $response->data->bytes());
        } else {
            self::assertInstanceOf(Record::class, $response->data);
            self::assertEquals($output, $response->data->toObject());
            self::checkGetters($response->data, $output);
        }
    }

    /** @return iterable<string, array{string, string, string, array<string, mixed>, int}> */
    public static function rejections(): iterable
    {
        $seen = [];
        foreach (self::successes() as [$module, $method, $operation, $record]) {
            if (isset($seen[$operation])) {
                continue;
            }
            $seen[$operation] = true;
            $statuses = array_keys($record['responses']);
            $clientFailures = array_filter($statuses, static fn (int $status): bool => $status >= 400 && $status < 500);
            $status = current($clientFailures);
            yield $operation => [$module, $method, $operation, $record, $status ?: 503];
        }
    }

    /** @param array<string, mixed> $record */
    #[DataProvider('rejections')]
    public function testEveryOperationPreservesStructuredFailures(
        string $module,
        string $method,
        string $operation,
        array $record,
        int $status,
    ): void {
        [$arguments] = self::input($operation, $record, 'application/json');
        $adapter = new ClientTestAdapter([
            new Response($status, ['content-type' => ['application/json']], '{"error":"synthetic_failure"}'),
        ]);
        $client = new VatClient('fixture-key', new Transport(adapter: $adapter));
        try {
            $client->{$module}()->{$method}(...$arguments);
            self::fail('An HTTP error was presented as a success.');
        } catch (ClientException $error) {
            self::assertSame($status, $error->status);
            self::assertSame('synthetic_failure', $error->serverCode());
            $kind = match ($status) {
                400, 413, 415, 422 => 'validation',
                401 => 'authentication',
                403 => 'authorization',
                404 => 'not_found',
                408 => 'request_timeout',
                409 => 'conflict',
                429 => 'rate_limit',
                503 => $record['behavior'] === 'mutation' ? 'unknown_outcome' : 'server_error',
                default => 'http_error',
            };
            self::assertSame($kind, $error->kind);
            self::assertCount(1, $adapter->requests);
        }
    }

    public function testPublicMethodInventoryIsExact(): void
    {
        $groups = self::jsonFile('contract/modules.json')['modules'];
        $methodMap = self::jsonFile('scripts/core-methods.json');
        $catalog = self::jsonFile('contract/operations.json')['operations'];
        $operations = array_merge(...array_values($groups));
        self::assertCount(14, $groups);
        self::assertCount(55, array_unique($operations));
        self::assertEqualsCanonicalizing(array_keys($catalog), $operations);
        self::assertEqualsCanonicalizing(array_keys($methodMap), $operations);
        self::assertCount(13, array_filter($catalog, static fn (array $entry) => $entry['operationId'] === null));

        $client = new VatClient(transport: new Transport(adapter: new ClientTestAdapter([])));
        foreach ($groups as $group => $members) {
            $module = new ReflectionClass($client->{$group}());
            $actual = array_map(static fn ($method) => $method->name, $module->getMethods());
            $extensions = match ($group) {
                'transactions', 'supplies' => ['pages', 'iterate'],
                'customerVat' => ['eventPages', 'iterateEvents'],
                default => [],
            };
            self::assertEqualsCanonicalizing(['__construct', ...$extensions, ...array_map(
                static fn ($operation) => $methodMap[$operation],
                $members,
            )], $actual);
        }
    }

    /**
     * @param array<string, mixed> $record
     * @return array{list<mixed>, string, array<string, string>, ?string}
     */
    private static function input(string $operation, array $record, string $media): array
    {
        $params = $record['request']['parameters'];
        $path = [];
        $queries = [];
        $headers = [];
        foreach ($params as $key => $parameter) {
            [$location, $name] = explode(':', $key, 2);
            if ($name === 'X-VAT-Expected-Context') {
                continue;
            }
            $value = self::sample(Schema::DEFINITIONS["$operation parameter $key"]);
            if ($name === 'format') {
                $value = $media === 'text/csv' ? 'csv' : 'json';
            }
            match ($location) {
                'path' => $path[$name] = $value,
                'query' => $queries[$name] = $value,
                'header' => $headers[$name] = $value,
                default => self::fail('Unsupported parameter location in the approved catalog.'),
            };
        }
        $target = explode(' ', $operation, 2)[1];
        $arguments = [];
        preg_match_all('/\{([^}]+)}/', $target, $matches);
        foreach ($matches[1] as $name) {
            $value = $path[$name];
            $arguments[] = $value;
            $target = str_replace('{' . $name . '}', rawurlencode((string) $value), $target);
        }

        $body = null;
        if ($record['request']['bodyRequired']) {
            $input = self::sample(Schema::DEFINITIONS["$operation request"]);
            $arguments[] = $input;
            $body = json_encode($input, JSON_THROW_ON_ERROR);
        }
        if ($queries !== []) {
            $arguments[] = array_reverse($queries, true);
            $query = [];
            ksort($queries);
            foreach ($queries as $name => $value) {
                $query[] = rawurlencode($name) . '=' . rawurlencode(
                    is_bool($value) ? ($value ? 'true' : 'false') : (string) $value,
                );
            }
            $target .= '?' . implode('&', $query);
        }
        if ($headers !== []) {
            $arguments[] = $headers;
        }
        return [$arguments, $target, array_change_key_case($headers), $body];
    }

    /** @param array<string, mixed> $record */
    private static function acceptedMedia(array $record, int $status, string $selected): string
    {
        if (isset($record['request']['parameters']['query:format'])) {
            return $selected;
        }
        return implode(', ', array_map(
            static fn (string $media) => explode(';', $media, 2)[0],
            array_keys($record['responses'][$status]['media']),
        ));
    }

    /** @param array<string, mixed> $schema */
    private static function sample(array $schema): mixed
    {
        if (isset($schema['ref'])) {
            return self::sample(Schema::DEFINITIONS[$schema['ref']]);
        }
        if (isset($schema['enum'])) {
            return $schema['enum'][0];
        }
        if (isset($schema['anyOf'])) {
            return self::sample($schema['anyOf'][0]);
        }
        return match ($schema['type']) {
            'object' => self::objectSample($schema),
            'array' => array_fill(0, $schema['minItems'] ?? 1, self::sample($schema['items'])),
            'integer' => ($schema['format'] ?? '') === 'int64'
                ? min(PHP_INT_MAX, $schema['maximum'] ?? PHP_INT_MAX)
                : max(1, $schema['minimum'] ?? 1),
            'number' => (float) ($schema['minimum'] ?? 1.5),
            'boolean' => false,
            'string' => self::textSample($schema),
            default => self::fail('Unsupported test schema type.'),
        };
    }

    /** @param array<string, mixed> $schema */
    private static function objectSample(array $schema): stdClass
    {
        $properties = $schema['properties'] ?? [];
        $keys = $schema['required'] ?? [];
        if ($keys === []) {
            $keys = array_slice(array_keys($properties), 0, $schema['minProperties'] ?? 1);
        }
        $object = new stdClass();
        foreach ($keys as $key) {
            $object->{$key} = self::sample($properties[$key]);
        }
        if ($properties === [] && is_array($schema['additionalProperties'] ?? null)) {
            for ($index = 0; $index < ($schema['minProperties'] ?? 0); ++$index) {
                $object->{'synthetic-' . $index} = self::sample($schema['additionalProperties']);
            }
        }
        return $object;
    }

    /** @param array<string, mixed> $schema */
    private static function textSample(array $schema): string
    {
        $format = $schema['format'] ?? '';
        if ($format === 'uuid') {
            return '00000000-0000-4000-8000-000000000001';
        }
        if ($format === 'uri') {
            return 'https://sdk.example.test/approve';
        }
        if ($format === 'date-time') {
            return '2026-01-02T03:04:05Z';
        }
        $candidates = ['2026-01-02', '2026-01', '2026-Q1', 'DE', 'EUR', '1212', '12345678', '9007199254740993',
            'ctx_' . str_repeat('a', 64), str_repeat('a', 64), 'x', str_repeat('x', $schema['minLength'] ?? 1)];
        foreach ($candidates as $value) {
            if (strlen($value) < ($schema['minLength'] ?? 0) || strlen($value) > ($schema['maxLength'] ?? 1000)) {
                continue;
            }
            if (!isset($schema['pattern']) || preg_match('~' . $schema['pattern'] . '~D', $value) === 1) {
                return $value;
            }
        }
        self::fail('Could not construct a value for the pinned string schema.');
    }

    private static function checkGetters(Record $record, stdClass $expected): void
    {
        foreach (get_object_vars($expected) as $name => $value) {
            self::assertTrue($record->has($name));
            $getter = 'get' . str_replace(' ', '', ucwords(str_replace('_', ' ', $name)));
            $actual = $record->{$getter}();
            if ($actual instanceof Record) {
                self::checkGetters($actual, $value);
            } elseif (is_array($actual) && ($actual[0] ?? null) instanceof Record) {
                foreach ($actual as $index => $item) {
                    self::checkGetters($item, $value[$index]);
                }
            } else {
                self::assertEquals($value, $actual);
            }
        }
    }

    /** @return array<string, mixed> */
    private static function jsonFile(string $path): array
    {
        $bytes = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
        return json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
    }
}
