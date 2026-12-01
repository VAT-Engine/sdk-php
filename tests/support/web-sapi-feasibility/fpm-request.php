<?php

declare(strict_types=1);

$requestCounter = static function (): int {
    static $count = 0;

    return ++$count;
};
$resources = static function (): array {
    $status = file_get_contents('/proc/self/status');
    preg_match('/^VmRSS:\s+(\d+)/m', $status, $rss);

    return [
        'threads' => count(scandir('/proc/self/task')) - 2,
        'fds' => count(scandir('/proc/self/fd')) - 3,
        'rssKiB' => (int) $rss[1],
    ];
};

// The execution section runs in the isolated FastCGI fixture.
$mode = $_GET['mode'];
$before = $resources();
$start = hrtime(true);
$curl = curl_init('https://sdk-cares-probe.invalid:' . getenv('VAT_TEST_TLS') . '/health');
curl_setopt_array($curl, [
    CURLOPT_DNS_SERVERS => '127.0.0.1:' . getenv('VAT_TEST_DNS'),
    CURLOPT_PROTOCOLS_STR => 'HTTPS',
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_CAINFO => '/tmp/vat-fpm-probe/loopback.pem',
    CURLOPT_PROXY => '',
    CURLOPT_NOPROXY => '*',
    CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
    CURLOPT_FRESH_CONNECT => true,
    CURLOPT_FORBID_REUSE => true,
    CURLOPT_NOSIGNAL => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_QUICK_EXIT => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT_MS => $mode === 'cancel' ? 2500 : 200,
    CURLOPT_TIMEOUT_MS => $mode === 'cancel' ? 2500 : 200,
    CURLOPT_NOPROGRESS => false,
    CURLOPT_XFERINFOFUNCTION => static fn (): int => $mode === 'cancel'
        && hrtime(true) - $start >= 50_000_000 ? 1 : 0,
]);
$response = curl_exec($curl);
$elapsed = (hrtime(true) - $start) / 1e6;
$errno = curl_errno($curl);
$http = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
unset($curl);
echo json_encode([
    'pid' => getmypid(), 'counter' => $requestCounter(), 'sapi' => PHP_SAPI,
    'php' => PHP_VERSION, 'curl' => curl_version()['version'], 'ares' => curl_version()['ares'] ?? null,
    'mode' => $mode, 'errno' => $errno, 'http' => $http, 'body' => $response,
    'elapsedMs' => round($elapsed, 1), 'before' => $before, 'after' => $resources(),
], JSON_THROW_ON_ERROR);
