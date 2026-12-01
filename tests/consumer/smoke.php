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
    public function isQualified(): bool
    {
        return true;
    }

    public function send(Request $request, BaseUrl $baseUrl, Invocation $invocation): Response
    {
        if ($baseUrl->resolve($request) !== 'https://api.vat-engine.app/health' || $invocation->remainingMs() <= 0) {
            throw new RuntimeException('Transport did not deliver the expected offline request.');
        }

        return new Response(200, ['content-type' => ['application/json']], "{ \"status\": \"ok\" }\n");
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
printf("Packed consumer passed on PHP %s\n", PHP_VERSION);
