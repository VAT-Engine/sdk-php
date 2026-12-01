<?php

declare(strict_types=1);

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
use VatEngine\Sdk\VatClient;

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

$binaryIdentity = static function (): array {
    $maps = file_get_contents('/proc/self/maps', false, null, 0, 262_144);
    if ($maps === false || strlen($maps) === 262_144) {
        throw new RuntimeException('Mapped binary inventory is unavailable.');
    }
    $mappings = [];
    $mappingFiles = [];
    foreach (explode("\n", $maps) as $line) {
        $fields = preg_split('/ +/', $line, 6);
        if (count($fields) !== 6 || !str_contains($fields[1], 'x') || !str_starts_with($fields[5], '/')) {
            continue;
        }
        $name = basename($fields[5]);
        $pattern = '/\A(?:curl\.so|lib(?:curl|cares|ssl|crypto)\.so\..+|ld-musl-.+|libc\.musl-.+'
            . '|mod_(?:php85|mpm_prefork)\.so)\z/D';
        if (preg_match($pattern, $name) !== 1) {
            continue;
        }
        $stream = fopen($fields[5], 'rb');
        if ($stream === false) {
            throw new RuntimeException('Could not open a mapped binary.');
        }
        try {
            $stat = fstat($stream);
            [$major, $minor] = array_map(hexdec(...), explode(':', $fields[3]));
            $device = $stat['dev'] ?? -1;
            if (
                $stat === false || $stat['ino'] !== (int) $fields[4]
                || (($device >> 8 & 0xfff) | ($device >> 32 & ~0xfff)) !== $major
                || (($device & 0xff) | ($device >> 12 & ~0xff)) !== $minor
            ) {
                throw new RuntimeException('The file no longer backs the executable mapping.');
            }
            $identity = ['deviceMajor' => $major, 'deviceMinor' => $minor, 'inode' => $stat['ino']];
            if (isset($mappingFiles[$name])) {
                if ($mappingFiles[$name] !== $identity) {
                    throw new RuntimeException('Mapped files with the same name have different identities.');
                }

                continue;
            }
            $digest = hash_init('sha256');
            if (hash_update_stream($digest, $stream) !== $stat['size']) {
                throw new RuntimeException('Could not hash the entire mapped file.');
            }
            $mappings[$name] = hash_final($digest);
            $mappingFiles[$name] = $identity;
        } finally {
            fclose($stream);
        }
    }
    $executable = readlink('/proc/self/exe');
    $hash = hash_file('sha256', '/proc/self/exe');
    if ($executable === false || $hash === false) {
        throw new RuntimeException('Worker executable identity is unavailable.');
    }
    ksort($mappings);
    ksort($mappingFiles);
    return [
        'executable' => basename($executable), 'executableSha256' => $hash,
        'mappings' => $mappings, 'mappingFiles' => $mappingFiles,
        'php' => PHP_VERSION, 'phpIntBytes' => PHP_INT_SIZE, 'phpZts' => PHP_ZTS,
        'libcurlHost' => curl_version()['host'],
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
$serverDetailMatches = false;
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
        new VatClient(transport: new Transport($destination, $adapter));
    } else {
        $adapter = new CurlAdapter($mode === 'untrusted' ? null : __DIR__ . '/peer.pem');
        $transport = new Transport(
            $destination,
            $adapter,
            new Options(connectTimeoutMs: $connectMs, timeoutMs: 42_000),
        );
        $callerBody = json_decode($body, flags: JSON_THROW_ON_ERROR);
        $client = new VatClient(
            $key,
            $transport,
            $mutation ? new TrustedBinding($destination, $context, Environment::Operational) : null,
            new ResilienceOptions(timeoutMs: $deadlineMs, maxAttempts: $attempts, baseDelayMs: 1, maxDelayMs: 1),
            static function (array $event) use (&$client, &$events, $callerBody): void {
                $events[] = $event;
                if ($event['phase'] === 'attempt' && $event['attempt'] === 2) {
                    $client->rotateApiKey('synthetic-replacement');
                    $callerBody->event->external_order_id = 'changed-after-dispatch';
                }
            },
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
        $result = $mutation
            ? $client->supplies()->commit($callerBody, $cancel)->status
            : $client->system()->health($cancel)->status;
    }
} catch (ClientException | TransportException $error) {
    $result = $error instanceof ClientException ? $error->kind : $error->failure->value;
    $serverCode = $error instanceof ClientException ? $error->serverCode() : null;
    $serverDetailMatches = $error instanceof ClientException && $error->serverDetail() === 'synthetic-echoed-detail';
    $diagnostics = (string) $error . print_r($error, true) . json_encode($events, JSON_THROW_ON_ERROR);
    foreach ([$key, $context, $destination, 'synthetic-echoed-detail', $body] as $private) {
        $redacted = $redacted && !str_contains($diagnostics, $private);
    }
}
$elapsed = (hrtime(true) - $start) / 1e6;
$modules = PHP_SAPI === 'apache2handler' ? apache_get_modules() : [];
$curl = extension_loaded('curl') ? curl_version() : [];
$facadePath = (string) (new ReflectionClass(VatClient::class))->getFileName();
header('Content-Type: application/json');
echo json_encode([
    'mode' => $mode, 'result' => $result, 'elapsedMs' => round($elapsed, 1),
    'pid' => getmypid(), 'sapi' => PHP_SAPI, 'php' => PHP_VERSION,
    'libcurl' => $curl['version'] ?? null, 'ares' => $curl['ares'] ?? null, 'ssl' => $curl['ssl_version'] ?? null,
    'asyncDns' => isset($curl['features']) && ($curl['features'] & CURL_VERSION_ASYNCHDNS) !== 0,
    'apachePrefork' => in_array('prefork', $modules, true),
    'serverCode' => $serverCode, 'serverDetailMatches' => $serverDetailMatches,
    'installed' => str_starts_with($facadePath, __DIR__ . '/vendor/'),
    'redacted' => $redacted, 'events' => array_column($events, 'phase'),
    'before' => $before, 'after' => $snapshot(), 'active' => $active,
    'workerBinaryIdentity' => $mode === 'warm' ? $binaryIdentity() : null,
], JSON_THROW_ON_ERROR);
