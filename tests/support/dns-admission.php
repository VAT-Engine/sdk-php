<?php

declare(strict_types=1);

use VatEngine\Sdk\Client\Client;
use VatEngine\Sdk\Client\ClientException;
use VatEngine\Sdk\Client\Environment;
use VatEngine\Sdk\Client\ResilienceOptions;
use VatEngine\Sdk\Client\TrustedBinding;
use VatEngine\Sdk\Transport\CurlAdapter;
use VatEngine\Sdk\Transport\Options;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\Transport;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/LoopbackHttpsPeer.php';
require __DIR__ . '/ResolverResources.php';

if ((curl_version()['ares'] ?? '') !== '') {
    printf("Threaded resolver admission probe is inapplicable to this c-ares build.\n");
    exit(0);
}

$directory = $argv[1];
$release = $directory . '/release';
$events = $directory . '/events';
$host = 'sdk-resolver-stall.invalid';
$origin = 'https://' . $host;
putenv('VAT_SDK_DNS_RELEASE=' . $release);
putenv('VAT_SDK_DNS_EVENTS=' . $events);
$health = new Request('GET', '/health');
$recover = static fn (string $target) => verifyLoopbackHttps(
    $directory,
    $target,
    static fn (string $url, string $certificate): Response =>
        (new Client(new Transport($url, new CurlAdapter($certificate))))->request('GET /health', $health),
);
if (($argv[2] ?? '') === 'fresh-worker') {
    $recover($host);
    printf("Fresh supervised worker verified HTTPS after the exhausted worker exited.\n");
    exit(0);
}

$expect = static function (string $kind, Closure $invoke): void {
    try {
        $invoke();
        throw new RuntimeException('Unexpected client success during the DNS admission probe.');
    } catch (ClientException $error) {
        if ($error->kind !== $kind) {
            throw new RuntimeException('Unexpected client outcome ' . $error->kind);
        }
    }
};
if (!touch($release) || file_put_contents($events, '') === false) {
    throw new RuntimeException('Cannot initialize synthetic DNS admission controls.');
}
$recover($host);
$baseline = resources();
if (!unlink($release)) {
    throw new RuntimeException('Cannot arm the synthetic resolver stall.');
}

$transport = new Transport($origin, options: new Options(connectTimeoutMs: 200));
$binding = new TrustedBinding($origin, 'ctx_' . str_repeat('a', 64), Environment::Operational);
$phases = [];
$strict = new Client(
    $transport,
    'synthetic-resolver-key',
    $binding,
    new ResilienceOptions(timeoutMs: 1500, failureThreshold: 1, cooldownMs: 25),
    static function (array $event) use (&$phases): void {
        $phases[] = $event['phase'];
    },
);
$protected = static fn () => $strict->request('POST /v1/supplies', new Request('POST', '/v1/supplies'));
$new = static fn () => new Client($transport, resilience: new ResilienceOptions(timeoutMs: 1500));
$call = static fn (Client $client, ?Closure $cancel = null): Response =>
    $client->request('GET /health', $health, $cancel);
$initialPhases = ['preflight', 'circuit_open', 'circuit_half_open', 'preflight', 'circuit_open'];
try {
    $expect('deadline_exceeded', $protected);
    $expect('circuit_open', $protected);
    usleep(35_000);
    $expect('deadline_exceeded', $protected);
    if ($phases !== $initialPhases || resolverEvents($events) !== 'SS') {
        throw new RuntimeException('Strict preflights and half-open admission did not count independently.');
    }

    $retrying = new Client($transport, resilience: new ResilienceOptions(1500, 3, 1, 1));
    $expect('deadline_exceeded', static fn () => $call($retrying));
    if (resolverEvents($events) !== str_repeat('S', 5)) {
        throw new RuntimeException('Each physical attempt must debit the shared resolver ceiling.');
    }

    $expect('cancelled', static fn () => $call($new(), static fn (): bool => true));
    $expect('cancelled', static fn () => $call($new(), static fn (): bool => strlen(resolverEvents($events)) === 6));
    $strict->rotateApiKey('replacement-resolver-key');
    $expect('deadline_exceeded', $protected);
    $recover('127.0.0.1');
    $expect('deadline_exceeded', static fn () => $call($new()));
    if (resolverEvents($events) !== str_repeat('S', 8)) {
        throw new RuntimeException('Preflight, cancellation and credential rotation must share the same ceiling.');
    }

    $strict->rotateApiKey('third-resolver-key');
    $expect('resolver_budget_exhausted', $protected);
    $expect('resolver_budget_exhausted', static fn () => $call($retrying));
    $expect('resolver_budget_exhausted', static fn () => $call($new()));
    if (resolverEvents($events) !== str_repeat('S', 8)) {
        throw new RuntimeException('An exhausted worker started an additional lookup.');
    }
    reportResources(6, 'admission-exhausted', 8, resources());
} finally {
    if (!touch($release)) {
        throw new RuntimeException('Cannot release synthetic resolver stall.');
    }
}

reportResources(6, 'admission-drained', 0, verifyCleanup($events, 8, $baseline));
$expect('resolver_budget_exhausted', static fn () => $call($new()));
if ($phases !== [...$initialPhases, 'preflight', 'circuit_open', 'preflight']) {
    throw new RuntimeException('A rejected preflight invoked the protected operation.');
}
printf(
    "Verified the eight-attempt worker ceiling across calls, clients, preflights, cancellation and breaker probes.\n",
);
