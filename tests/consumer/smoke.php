<?php

use VatEngine\Sdk\Generated\Model\AuthContextID;
use VatEngine\Sdk\Platform;
use VatEngine\Sdk\Transport\Adapter;
use VatEngine\Sdk\Transport\BaseUrl;
use VatEngine\Sdk\Transport\Failure;
use VatEngine\Sdk\Transport\Invocation;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\Transport\TransportException;
use VatEngine\Sdk\Wire\WireCodec;
use VatEngine\Sdk\Wire\WireException;
use VatEngine\Sdk\VatClient;

require __DIR__ . '/vendor/autoload.php';

Platform::assertSupported();
$codec = new WireCodec();
$schema = 'GET /v1/reports/locked-return-periods/union-oss/exports/{exportID} parameter path:exportID';
if ($codec->encode(9223372036854775807, $schema) !== '9223372036854775807') {
    throw new RuntimeException('Precision was lost during package consumption.');
}
if (AuthContextID::fromWire('ctx_' . str_repeat('a', 64))->getValue() !== 'ctx_' . str_repeat('a', 64)) {
    throw new RuntimeException('PSR-4 model did not round-trip.');
}
try {
    $codec->encode('9223372036854775807', $schema);
} catch (WireException) {
    $weakCallerRejected = true;
}
if (!isset($weakCallerRejected)) {
    throw new RuntimeException('Weak PHP caller bypassed the integer guard.');
}

if (!extension_loaded('curl')) {
    try {
        new Transport();
        throw new RuntimeException('The reference transport must require ext-curl.');
    } catch (TransportException $error) {
        if ($error->failure !== Failure::CurlUnavailable || $error->possiblyDispatched) {
            throw new RuntimeException('The reference transport has an invalid missing-curl failure.');
        }
    }
}

$adapter = new class implements Adapter {
    public int $calls = 0;

    public function isQualified(): bool
    {
        return true;
    }

    public function send(Request $request, BaseUrl $baseUrl, Invocation $invocation): Response
    {
        ++$this->calls;
        $contextId = 'ctx_' . str_repeat('a', 64);
        $url = $baseUrl->resolve($request);
        if (!str_starts_with($url, 'https://api.vat-engine.app/') || $invocation->remainingMs() <= 0) {
            throw new RuntimeException('Transport did not deliver the expected offline request.');
        }
        $json = ['content-type' => ['application/json']];
        $headers = $request->headers();
        return match ($request->target()) {
            '/health' => new Response(200, $json, "{ \"status\": \"ok\" }\n"),
            '/v1/auth/context' => new Response(200, $json + [
                'cache-control' => ['no-store'],
                'x-vat-environment' => ['production'],
            ], json_encode(['context_id' => $contextId, 'environment' => 'production', 'scopes' => ['read-only']])),
            '/v1/transactions?country=DE', '/v1/transactions?country=DE&cursor=cursor%2B1' =>
                ($headers['x-vat-expected-context'] ?? null) === $contextId
                    ? new Response(200, $json, str_ends_with($request->target(), 'DE')
                        ? '{"transactions":[],"next_cursor":"cursor+1"}'
                        : '{"transactions":[],"next_cursor":null}')
                    : throw new RuntimeException('Pagination lost the expected context.'),
            '/v1/reports/locked-return-periods/union-oss/exports/9007199254740993' =>
                new Response(200, $json + ['content-disposition' => ['attachment; filename=../unsafe.json']],
                    "{ \"value\": 9007199254740993 }\r\n"),
            default => throw new RuntimeException('Packed consumer sent an unexpected request.'),
        };
    }
};
$result = (new Transport(adapter: $adapter))->send(new Request('GET', '/health'));
if ($result->status !== 200 || $result->body() !== "{ \"status\": \"ok\" }\n") {
    throw new RuntimeException('Packed transport did not preserve the synthetic response.');
}
$health = (new VatClient(transport: new Transport(adapter: $adapter)))->system()->health();
if ($health->status !== 200 || $health->data->getStatus() !== 'ok' || !$health->data->has('status')) {
    throw new RuntimeException('The installed public facade did not return the typed CORE result.');
}
$client = new VatClient('synthetic-consumer-key', new Transport(adapter: $adapter));
$calls = $adapter->calls;
$pages = $client->transactions()->pages(['country' => 'DE']);
if ($adapter->calls !== $calls) {
    throw new RuntimeException('Pagination was not lazy in the installed package.');
}
$cursors = [];
foreach ($pages as $page) {
    $cursors[] = $page->data->getNextCursor();
}
if ($cursors !== ['cursor+1', null] || $adapter->calls !== $calls + 3) {
    throw new RuntimeException('The installed client did not traverse both pages under one context.');
}
$expected = "{ \"value\": 9007199254740993 }\r\n";
$download = $client->reports()->downloadLockedUnionOssExport(9007199254740993)
    ->prepareDownload(hash('sha256', $expected), strlen($expected));
if ($download->bytes() !== $expected || $download->filename !== 'vat-engine-export.json') {
    throw new RuntimeException('The installed client did not preserve the checked immutable download.');
}
printf("Packed consumer passed on PHP %s\n", PHP_VERSION);
