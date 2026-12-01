<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use VatEngine\Sdk\Client\Client;
use VatEngine\Sdk\Client\ClientException;
use VatEngine\Sdk\Client\ResilienceOptions;
use VatEngine\Sdk\Transport\Failure;
use VatEngine\Sdk\Transport\Invocation;
use VatEngine\Sdk\Transport\Options;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\ResponseCollector;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\Transport\TransportException;
use VatEngine\Sdk\VatClient;

final class DeveloperExperienceTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/ClientTestAdapter.php';
        require_once __DIR__ . '/../support/replay-clock.php';
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function filenames(): iterable
    {
        yield 'normal' => [['attachment; filename="locked-export.json"'], 'locked-export.json'];
        yield 'UTF-8 extended' => [
            ['attachment; filename="old.json"; filename*=UTF-8\'en\'R%C3%A9sum%C3%A9.json'], 'Résumé.json',
        ];
        yield 'traversal' => [['attachment; filename="../file.json"'], 'vat-engine-export.json'];
        yield 'encoded traversal' => [['attachment; filename*=UTF-8\'\'%2fetc.json'], 'vat-engine-export.json'];
        yield 'Windows path' => [['attachment; filename="C:\\file.json"'], 'vat-engine-export.json'];
        yield 'reserved Windows device' => [['attachment; filename="LPT².output.json"'], 'vat-engine-export.json'];
        yield 'wrong suffix' => [['attachment; filename=data.exe'], 'vat-engine-export.json'];
        yield 'missing' => [[], 'vat-engine-export.json'];
        yield 'duplicate header' => [
            ['attachment; filename=one.json', 'attachment; filename=two.json'], 'vat-engine-export.json',
        ];
        yield 'duplicate parameter' => [
            ['attachment; filename=one.json; FILENAME=two.json'], 'vat-engine-export.json',
        ];
        yield 'invalid UTF-8' => [['attachment; filename*=UTF-8\'\'%FF.json'], 'vat-engine-export.json'];
        yield 'overlong' => [['attachment; filename=' . str_repeat('a', 129) . '.json'], 'vat-engine-export.json'];
    }

    /** @param list<string> $dispositions */
    #[DataProvider('filenames')]
    public function testImmutableArtifactIntegrityAndUntrustedFilenames(array $dispositions, string $filename): void
    {
        $digest = '35d90d762ca3a4f9157b7344d344e3d0cce54c97ddaa97e686b600ac867b3bb7';
        $bytes = file_get_contents(__DIR__ . '/../../contract/fixtures/payloads/locked-export.json');
        self::assertIsString($bytes);
        $adapter = new ClientTestAdapter([
            new Response(200, ['content-type' => ['application/json'], 'content-disposition' => $dispositions], $bytes),
        ]);
        $response = self::client($adapter)->reports()->downloadLockedUnionOssExport(PHP_INT_MAX);
        $download = $response->prepareDownload(strtoupper($digest), 68);
        self::assertSame($filename, $download->filename);
        self::assertSame($digest, $download->sha256Hex);
        self::assertSame(68, $download->byteLength);
        self::assertSame($bytes, $download->bytes());
        self::assertSame(
            '/v1/reports/locked-return-periods/union-oss/exports/9223372036854775807',
            $adapter->requests[0]->target(),
        );
        self::error('integrity_mismatch', static fn () => $response->prepareDownload(str_repeat('b', 64)));
        self::error('integrity_mismatch', static fn () => $response->prepareDownload(expectedByteLength: 69));
        self::error('invalid_request', static fn () => $response->prepareDownload(expectedByteLength: '68'));
        self::error('invalid_request', static fn () => $response->prepareDownload('invalid'));
        self::assertCount(1, $adapter->requests);
        self::assertSame(['byteLength' => 68], $download->__debugInfo());
    }

    public function testExportMetadataAndBytesAreExplicitAndMalformedArgumentsStayRedacted(): void
    {
        $marker = 'export-fixture-redaction';
        $bytes = '{"value":"' . $marker . '"}';
        $disposition = 'attachment; filename=' . $marker . '.json';
        $headers = ['content-type' => ['application/json'], 'content-disposition' => [$disposition]];
        $client = self::client(new ClientTestAdapter([new Response(200, $headers, $bytes)]));
        $response = $client->reports()->downloadLockedUnionOssExport(1);
        $download = $response->prepareDownload(hash('sha256', $bytes), strlen($bytes));
        self::assertSame([$disposition], $response->header('content-disposition'));
        self::assertSame($marker . '.json', $download->filename);
        self::assertSame($bytes, $download->bytes());
        self::assertStringNotContainsString($marker, print_r($response, true) . print_r($download, true));

        $previous = ini_set('zend.exception_ignore_args', '0');
        self::assertNotFalse($previous);
        try {
            $response->prepareDownload(expectedByteLength: $marker);
            self::fail('A non-integer byte length was accepted.');
        } catch (ClientException $failure) {
            self::assertSame('invalid_request', $failure->kind);
            self::assertStringContainsString('SensitiveParameterValue', print_r($failure->getTrace(), true));
            self::assertStringNotContainsString($marker, print_r($failure->getTrace(), true));
            self::assertStringNotContainsString($marker, (string) $failure . print_r($failure, true));
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function testCsvAndNonExport(): void
    {
        $bytes = file_get_contents(__DIR__ . '/../../contract/fixtures/payloads/transactions.csv');
        self::assertIsString($bytes);
        $client = self::client(new ClientTestAdapter([
            new Response(200, ['content-type' => ['text/csv; charset=utf-8']], $bytes),
            self::health('{"status":"ok"}'),
        ]));
        $response = $client->transactions()->export(['from' => '2026-01-01', 'to' => '2026-01-31']);
        $download = $response->prepareDownload('fc6c27e55415c2b166f7525e70c3fa8bea16976c07348a39c72e8153c1482746');
        self::assertSame($bytes, $download->bytes());
        self::assertSame('vat-engine-export.csv', $download->filename);
        self::error('invalid_request', static fn () => $client->system()->health()->prepareDownload());
    }

    public function testExactRequestCodecBoundaryRejectsBeforeDispatch(): void
    {
        $response = new Response(400, ['content-type' => ['application/json']], '{"error":"synthetic_rejection"}');
        $adapter = new ClientTestAdapter([$response]);
        $client = self::client($adapter);
        $body = (object) [
            'country' => 'DE', 'currency' => 'EUR', 'tax_class_id' => 'standard',
            'gross_amount_minor' => 9007199254740993, 'price_includes_vat' => false, 'padding' => '',
        ];
        $body->padding = str_repeat('a', 1_048_576 - strlen(json_encode($body, JSON_THROW_ON_ERROR)));
        self::error('validation', static fn () => $client->vat()->calculateAndPersist($body));
        self::assertSame(1_048_576, strlen($adapter->requests[0]->body() ?? ''));
        $body->padding .= 'a';
        self::error('invalid_request', static fn () => $client->vat()->calculateAndPersist($body));
        self::assertCount(1, $adapter->requests);
    }

    public function testExactJsonResponseBoundaryIsIndependentOfTransportLimit(): void
    {
        $start = '{"status":"ok"}';
        $atLimit = $start . str_repeat(' ', 16_777_216 - strlen($start));
        $over = $atLimit . ' ';
        $adapter = new ClientTestAdapter([self::health($atLimit), self::health($over), self::health($over)]);
        $client = self::client($adapter, new Options(maxResponseBytes: 16_777_217));
        self::assertSame('ok', $client->system()->health()->data->getStatus());
        self::error('malformed_response', static fn () => $client->system()->health());
        $raw = $client->reports()->downloadLockedUnionOssExport(1)->prepareDownload(expectedByteLength: 16_777_217);
        self::assertSame($over, $raw->bytes());
        self::assertCount(3, $adapter->requests);
    }

    public function testTransportCapDefaultUpperBoundAndActualByteCollection(): void
    {
        self::assertSame(16_777_216, (new Options())->maxResponseBytes);
        try {
            new Options(maxResponseBytes: 134_217_729);
            self::fail('Transport limit above the maximum was accepted.');
        } catch (TransportException $error) {
            self::assertSame(Failure::Configuration, $error->failure);
        }

        $max = new Options(maxResponseBytes: 134_217_728);
        foreach ([134_217_728 => null, 134_217_729 => Failure::BodyLimit] as $declared => $expected) {
            $collector = new ResponseCollector(new Invocation($max, null));
            $collector->header("HTTP/1.1 200 OK\r\n");
            $collector->header("Content-Length: $declared\r\n");
            $collector->header("\r\n");
            self::assertSame($expected, $collector->failure());
        }

        $bytes = str_repeat('a', 1024);
        $collector = new ResponseCollector(new Invocation(new Options(maxResponseBytes: 1024), null));
        $collector->header("HTTP/1.1 200 OK\r\n");
        $collector->header("Transfer-Encoding: chunked\r\n");
        $collector->header("\r\n");
        self::assertSame(1024, $collector->write($bytes));
        self::assertSame($bytes, $collector->finish()->body());
        self::assertSame(0, $collector->write('a'));
        self::assertSame(Failure::BodyLimit, $collector->failure());
    }

    #[RunInSeparateProcess]
    public function testCircuitTransitionsAreSanitizedAndObserverThrowsAreIsolated(): void
    {
        $adapter = new ClientTestAdapter([new Response(503, [], ''), self::health('{"status":"ok"}')]);
        $transitions = [];
        $observer = static function (array $event) use (&$transitions): void {
            if (str_starts_with($event['phase'], 'circuit_')) {
                $transitions[] = $event;
                throw new \RuntimeException('observer failure');
            }
        };
        $client = new Client(
            new Transport(adapter: $adapter),
            resilience: new ResilienceOptions(failureThreshold: 1, cooldownMs: 1_000),
            diagnostic: $observer,
        );
        $send = static fn () => $client->request('GET /health', new Request('GET', '/health'));
        self::error('server_error', $send);
        self::error('circuit_open', $send);
        $GLOBALS['vatEngineTestClockOffsetNs'] = 1_100_000_000;
        try {
            self::assertSame(200, $send()->status);
        } finally {
            unset($GLOBALS['vatEngineTestClockOffsetNs']);
        }
        self::assertCount(2, $adapter->requests);
        self::assertSame([
            ['phase' => 'circuit_open', 'operation' => 'GET /health', 'attempt' => 0],
            ['phase' => 'circuit_half_open', 'operation' => 'GET /health', 'attempt' => 0],
            ['phase' => 'circuit_closed', 'operation' => 'GET /health', 'attempt' => 0],
        ], $transitions);
    }

    private static function client(ClientTestAdapter $adapter, ?Options $options = null): VatClient
    {
        return new VatClient(
            'synthetic-export-key',
            new Transport(adapter: $adapter, options: $options ?? new Options()),
        );
    }

    private static function health(string $body): Response
    {
        return new Response(200, ['content-type' => ['application/json']], $body);
    }

    /** @param Closure(): mixed $call */
    private static function error(string $kind, Closure $call): void
    {
        try {
            $call();
        } catch (ClientException $error) {
            self::assertSame($kind, $error->kind);
            return;
        }
        self::fail("Expected $kind.");
    }
}
