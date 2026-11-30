<?php

declare(strict_types=1);

use VatEngine\Sdk\Transport\Response;

/**
 * @param Closure(string, string): Response $send The test client gets the origin and synthetic CA only.
 */
function verifyLoopbackHttps(string $directory, string $host, Closure $send): void
{
    $certificate = $directory . '/loopback.pem';
    $key = $directory . '/loopback.key';
    $san = $host === '127.0.0.1' ? 'IP:' . $host : 'DNS:' . $host;
    $certificateProcess = proc_open([
        'openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
        '-subj', '/CN=SDK loopback fixture', '-addext', 'subjectAltName=' . $san,
        '-keyout', $key, '-out', $certificate,
    ], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if ($certificateProcess === false || proc_close($certificateProcess) !== 0) {
        throw new RuntimeException('Cannot generate the synthetic TLS certificate.');
    }
    $body = "{ \"id\": 9007199254740993, \"status\": \"ok\" }\r\n";
    $reply = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nX-Request-ID: loopback-qa\r\n"
        . "Content-Length: " . strlen($body) . "\r\n\r\n" . $body;
    $configuration = base64_encode(json_encode([
        'certificate' => $certificate, 'key' => $key, 'mode' => 'reply', 'reply' => base64_encode($reply),
    ], JSON_THROW_ON_ERROR));
    $peer = proc_open([PHP_BINARY, __DIR__ . '/http-peer.php', $configuration], [1 => ['pipe', 'w']], $pipes);
    if ($peer === false) {
        throw new RuntimeException('Cannot start the synthetic HTTPS peer.');
    }
    $stdout = $pipes[1];
    try {
        stream_set_timeout($stdout, 5);
        $address = fgets($stdout);
        if (!is_string($address) || !preg_match('/\A127\.0\.0\.1:([1-9][0-9]*)\r?\n\z/', $address, $match)) {
            throw new RuntimeException('Unexpected synthetic HTTPS endpoint.');
        }
        $response = $send('https://' . $host . ':' . $match[1], $certificate);
        if (
            $response->status !== 200 || $response->contentType() !== 'application/json'
            || $response->requestId() !== 'loopback-qa' || $response->body() !== $body
        ) {
            throw new RuntimeException('The verified HTTPS response did not preserve the synthetic fixture.');
        }
        $line = fgets($stdout);
        if (!is_string($line)) {
            throw new RuntimeException('The synthetic HTTPS peer did not record the request.');
        }
        $ledger = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if ($ledger[0] !== 'GET /health HTTP/1.1' || $ledger[2] !== '' || fgets($stdout) !== false || !feof($stdout)) {
            throw new RuntimeException('The peer must record exactly one bodyless HTTPS request.');
        }
    } finally {
        fclose($stdout);
        proc_terminate($peer);
        proc_close($peer);
        unlink($key);
        unlink($certificate);
    }
}
