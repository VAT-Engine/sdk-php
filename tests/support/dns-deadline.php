<?php

declare(strict_types=1);

use VatEngine\Sdk\Transport\CurlAdapter;
use VatEngine\Sdk\Transport\Failure;
use VatEngine\Sdk\Transport\Options;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\Transport;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/LoopbackHttpsPeer.php';
require __DIR__ . '/ResolverResources.php';

if ((curl_version()['ares'] ?? '') !== '') {
    printf("Threaded resolver lifecycle probe is inapplicable to this c-ares build.\n");
    exit(0);
}

$directory = $argv[1];
$release = $directory . '/release';
$events = $directory . '/events';
$host = 'sdk-resolver-stall.invalid';
if (!touch($release) || file_put_contents($events, '') === false) {
    throw new RuntimeException('Cannot initialize synthetic resolver controls.');
}
putenv('VAT_SDK_DNS_RELEASE=' . $release);
putenv('VAT_SDK_DNS_EVENTS=' . $events);
$request = new Request('GET', '/health');
$recover = static fn () => verifyLoopbackHttps(
    $directory,
    $host,
    static fn (string $url, string $certificate): Response =>
        (new Transport($url, new CurlAdapter($certificate)))->send($request),
);
$recover();
$baseline = resources();
reportResources(0, 'warm-baseline', 0, $baseline);
printf("Threaded resolver runtime PHP %s / libcurl %s\n", PHP_VERSION, curl_version()['version']);

$connection = new Transport('https://' . $host, options: new Options(connectTimeoutMs: 200, timeoutMs: 5_000));
$overall = new Transport('https://' . $host, options: new Options(connectTimeoutMs: 5_000, timeoutMs: 200));
$cancellable = new Transport('https://' . $host, options: new Options(timeoutMs: 5_000));
$burst = ['connection', 'overall', 'cancel', 'connection', 'overall', 'cancel', 'connection', 'overall'];
$stress = array_fill(0, 24, 'connection');
$cycles = [$burst, $burst, $burst, $stress, $stress];

foreach ($cycles as $index => $scenarios) {
    $cycle = $index + 1;
    if (!unlink($release) || file_put_contents($events, '') === false) {
        throw new RuntimeException('Cannot arm the synthetic resolver stall.');
    }
    try {
        expectFailure($cancellable, $request, Failure::Cancelled, static fn (): bool => true);
        $times = [];
        foreach ($scenarios as $attempt => $scenario) {
            $mode = $scenario === 'cancel' ? $cancellable : ($scenario === 'connection' ? $connection : $overall);
            $cancel = $scenario === 'cancel'
                ? static fn (): bool => strlen(resolverEvents($events)) > $attempt
                : null;
            $expected = $cancel === null ? Failure::Deadline : Failure::Cancelled;
            $elapsed = expectFailure($mode, $request, $expected, $cancel);
            if (
                ($cancel === null && ($elapsed < 100 || $elapsed >= 1_500))
                || ($cancel !== null && $elapsed >= 3_500)
                || resolverEvents($events) !== str_repeat('S', $attempt + 1)
            ) {
                throw new RuntimeException('The deadline or resolver lifecycle did not match the fault scenario.');
            }
            $times[$scenario][] = (int) round($elapsed);
        }

        $count = count($scenarios);
        $stalled = resources();
        reportResources($cycle, 'stalled', $count, $stalled);
        $maxTimes = json_encode(array_map('max', $times), JSON_THROW_ON_ERROR);
        printf("Cycle %d maximum return times in ms %s\n", $cycle, $maxTimes);
        if ($stalled['threads'] !== $baseline['threads'] + $count) {
            throw new RuntimeException('The process did not expose each outstanding resolver thread.');
        }
    } finally {
        if (!touch($release)) {
            throw new RuntimeException('Cannot release the synthetic resolver stall.');
        }
    }

    $releaseTime = hrtime(true);
    reportResources($cycle, 'drained', 0, verifyCleanup($events, $count, $baseline));
    printf("Cycle %d drain observed in %.0f ms\n", $cycle, (hrtime(true) - $releaseTime) / 1e6);
    $recover();
    reportResources($cycle, 'https-recovered', 0, verifyCleanup($events, $count, $baseline));
}
