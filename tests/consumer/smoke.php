<?php

use VatEngine\Sdk\Generated\Model\AuthContextID;
use VatEngine\Sdk\Platform;
use VatEngine\Sdk\Wire\WireCodec;
use VatEngine\Sdk\Wire\WireException;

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
    printf("Packed consumer passed on PHP %s\n", PHP_VERSION);
    return;
}
throw new RuntimeException('Weak PHP caller bypassed the integer guard.');
