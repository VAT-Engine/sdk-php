<?php

declare(strict_types=1);

use VatEngine\Sdk\Wire\WireCodec;

// Load only the guard and entry point so Composer platform_check cannot mask the SDK's own guard.
require __DIR__ . '/../../src/Platform.php';
require __DIR__ . '/../../src/Wire/WireCodec.php';

if (PHP_INT_SIZE !== 4) {
    throw new RuntimeException('This test requires an actual 32-bit PHP process.');
}
try {
    new WireCodec();
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'VAT Engine SDK requires a 64-bit PHP runtime.') {
        throw $error;
    }
    printf("SDK rejected PHP %s with %d-bit integers.\n", PHP_VERSION, PHP_INT_SIZE * 8);
    return;
}
throw new RuntimeException('SDK accepted an unsupported integer width.');
