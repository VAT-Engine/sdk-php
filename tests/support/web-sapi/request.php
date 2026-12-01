<?php

declare(strict_types=1);

use VatEngine\Sdk\Client\Client;
use VatEngine\Sdk\Client\ClientException;
use VatEngine\Sdk\Client\Environment;
use VatEngine\Sdk\Client\ResilienceOptions;
use VatEngine\Sdk\Client\TrustedBinding;
use VatEngine\Sdk\Transport\Adapter;
use VatEngine\Sdk\Transport\BaseUrl;
use VatEngine\Sdk\Transport\CurlAdapter;
use VatEngine\Sdk\Transport\Invocation;
use VatEngine\Sdk\Transport\Options;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\Transport\TransportException;

require __DIR__ . '/vendor/autoload.php';

$snapshot = static function (): array {
    $status = file_get_contents('/proc/self/status');
    preg_match('/^VmRSS:\s+(\d+)/m', $status, $rss);
    preg_match('/^RssAnon:\s+(\d+)/m', $status, $anonymous);
    $fds = array_diff(scandir('/proc/self/fd'), ['.', '..']);
    $sockets = 0;
    foreach ($fds as $fd) {
        $target = @readlink('/proc/self/fd/' . $fd);
        $sockets += (int) (is_string($target) && str_starts_with($target, 'socket:'));
    }

    return [
        'threads' => count(scandir('/proc/self/task')) - 2,
        'fds' => count($fds) - 1,
        'sockets' => $sockets,
        'rssKiB' => (int) $rss[1],
        'anonymousKiB' => (int) $anonymous[1],
    ];
};

$mode = $_GET['mode'];
$host = match ($mode) {
    'v6' => 'v6.sdk-probe.invalid',
    'hostname' => 'other.sdk-probe.invalid',
    default => 'core.sdk-probe.invalid',
};
$destination = 'https://' . $host . ':' . file_get_contents(__DIR__ . '/port');
$context = 'ctx_' . str_repeat('a', 64);
$key = $mode === 'mismatch' ? 'synthetic-wrong-account' : 'synthetic-full';
$body = file_get_contents(__DIR__ . '/supply.json');
$mutation = in_array(
    $mode,
    ['strict-dns', 'mismatch', 'strict', 'retry', 'lost-single', 'late', 'assertion', 'redirect'],
    true,
);
$operation = $mutation ? 'POST /v1/supplies' : 'GET /health';
$attempts = in_array($mode, ['retry', 'late', 'dns-retry'], true) ? 2 : 1;
$connectMs = match ($mode) {
    'connect', 'dns-retry', 'strict-dns' => 200,
    default => 2500,
};
$deadlineMs = match ($mode) {
    'logical' => 220,
    'late' => 40_000,
    default => 3300,
};
$before = $snapshot();
$active = null;
$events = [];
$redacted = true;
$start = hrtime(true);
$result = null;
$serverCode = null;
try {
    if ($mode === 'injected') {
        $adapter = new class implements Adapter {
            public function isQualified(): bool
            {
                return true;
            }

            public function send(Request $request, BaseUrl $baseUrl, Invocation $invocation): Response
            {
                throw new LogicException('An injected transport was invoked.');
            }
        };
        new Client(new Transport($destination, $adapter));
    } else {
        $adapter = new CurlAdapter($mode === 'untrusted' ? null : __DIR__ . '/peer.pem');
        $transport = new Transport(
            $destination,
            $adapter,
            new Options(connectTimeoutMs: $connectMs, timeoutMs: 42_000),
        );
        $callerBody = $body;
        $client = new Client(
            $transport,
            $key,
            $mutation ? new TrustedBinding($destination, $context, Environment::Operational) : null,
            new ResilienceOptions(timeoutMs: $deadlineMs, maxAttempts: $attempts, baseDelayMs: 1, maxDelayMs: 1),
            static function (array $event) use (&$client, &$events, &$callerBody): void {
                $events[] = $event;
                if ($event['phase'] === 'attempt' && $event['attempt'] === 2) {
                    $client->rotateApiKey('synthetic-replacement');
                    $callerBody = '{}';
                }
            },
        );
        $request = new Request(
            $mutation ? 'POST' : 'GET',
            $mutation ? '/v1/supplies' : '/health',
            $mutation ? ['Content-Type' => 'application/json'] : [],
            $mutation ? $callerBody : null,
        );
        $cancel = $mode === 'cancel'
            ? static function () use ($start, &$active, $snapshot): bool {
                if (hrtime(true) - $start < 50_000_000) {
                    return false;
                }
                $active ??= $snapshot();

                return true;
            }
            : null;
        $result = $client->request($operation, $request, $cancel)->status;
    }
} catch (ClientException | TransportException $error) {
    $result = $error instanceof ClientException ? $error->kind : $error->failure->value;
    $serverCode = $error instanceof ClientException ? $error->serverCode() : null;
    $diagnostics = (string) $error . print_r($error, true) . json_encode($events, JSON_THROW_ON_ERROR);
    foreach ([$key, $context, $destination, 'synthetic-echoed-detail', $body] as $private) {
        $redacted = $redacted && !str_contains($diagnostics, $private);
    }
}
$elapsed = (hrtime(true) - $start) / 1e6;
$modules = PHP_SAPI === 'apache2handler' ? apache_get_modules() : [];
$curl = curl_version();
header('Content-Type: application/json');
echo json_encode([
    'mode' => $mode, 'result' => $result, 'elapsedMs' => round($elapsed, 1),
    'pid' => getmypid(), 'sapi' => PHP_SAPI, 'php' => PHP_VERSION,
    'libcurl' => $curl['version'], 'ares' => $curl['ares'] ?? null, 'ssl' => $curl['ssl_version'],
    'asyncDns' => ($curl['features'] & CURL_VERSION_ASYNCHDNS) !== 0,
    'apachePrefork' => in_array('prefork', $modules, true),
    'serverCode' => $serverCode,
    'installed' => str_starts_with((string) (new ReflectionClass(Client::class))->getFileName(), __DIR__ . '/vendor/'),
    'redacted' => $redacted, 'events' => array_column($events, 'phase'),
    'before' => $before, 'after' => $snapshot(), 'active' => $active,
], JSON_THROW_ON_ERROR);
