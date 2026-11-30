<?php

declare(strict_types=1);

use VatEngine\Sdk\Transport\Failure;
use VatEngine\Sdk\Transport\Options;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\Transport\TransportException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if ((curl_version()['ares'] ?? '') !== '') {
    printf("Threaded resolver deadline probe is inapplicable to this c-ares build.\n");
    exit(0);
}

$deadlines = [
    'connection' => new Options(connectTimeoutMs: 200, timeoutMs: 5_000),
    'overall' => new Options(connectTimeoutMs: 5_000, timeoutMs: 200),
];
foreach ($deadlines as $limit => $options) {
    $transport = new Transport('https://sdk-resolver-stall.invalid', options: $options);
    $request = new Request('GET', '/health');
    $start = hrtime(true);
    try {
        $transport->send($request);
        throw new RuntimeException('The stalled synthetic resolver unexpectedly succeeded.');
    } catch (TransportException $error) {
        $elapsed = (hrtime(true) - $start) / 1e6;
        printf("Stalled resolver %s deadline: %s in %.0f ms\n", $limit, $error->failure->value, $elapsed);
        if ($error->failure !== Failure::Deadline || $elapsed < 100 || $elapsed >= 1_500) {
            throw new RuntimeException('The invocation did not meet its resolver deadline.');
        }
    }
}
