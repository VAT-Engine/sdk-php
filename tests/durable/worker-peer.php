<?php

declare(strict_types=1);

$directory = $argv[1];
$server = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create([
    'ssl' => ['local_cert' => $directory . '/local.pem', 'local_pk' => $directory . '/local.key'],
]));
if ($server === false) {
    exit(1);
}
echo stream_socket_get_name($server, false) . "\n";
flush();

while (($connection = @stream_socket_accept($server, (int) ($argv[2] ?? 60))) !== false) {
    stream_set_timeout($connection, 4);
    if (!@stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        fclose($connection);
        continue;
    }
    $line = fgets($connection);
    if (!is_string($line)) {
        fclose($connection);
        continue;
    }
    $headers = [];
    while (($header = fgets($connection)) !== false && $header !== "\r\n") {
        [$name, $value] = explode(':', $header, 2);
        $headers[strtolower($name)] = trim($value);
    }
    $length = (int) ($headers['content-length'] ?? 0);
    $bytes = $length > 0 ? stream_get_contents($connection, $length) : '';
    $plan = json_decode(file_get_contents($directory . '/plan.json'), true, flags: JSON_THROW_ON_ERROR);
    $reply = str_starts_with($line, 'GET ') ? $plan['probe'] : $plan['post'];
    file_put_contents($directory . '/traffic.jsonl', json_encode([
        'request' => trim($line),
        'body' => $bytes,
        'assertion' => $headers['x-vat-expected-context'] ?? null,
        'media' => $headers['content-type'] ?? null,
        'accept' => $headers['accept'] ?? null,
        'keyHash' => hash('sha256', $headers['x-api-key'] ?? ''),
        ...(isset($reply['requestId']) ? ['responseRequestId' => $reply['requestId']] : []),
    ], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    if (isset($reply['effect']) || isset($reply['duplicateOf'])) {
        $ledgerPath = $directory . '/effects.json';
        $ledger = is_file($ledgerPath) ? json_decode(file_get_contents($ledgerPath), true, flags: JSON_THROW_ON_ERROR)
            : [];
        if (isset($reply['effect'])) {
            if (isset($ledger[$reply['effect']])) {
                exit(2);
            }
            $ledger[$reply['effect']] = $bytes;
            file_put_contents($ledgerPath, json_encode($ledger, JSON_THROW_ON_ERROR), LOCK_EX);
            if (isset($reply['retainedReceipt'])) {
                $retained = json_encode($reply['retainedReceipt'], JSON_THROW_ON_ERROR);
                file_put_contents($directory . '/' . $reply['effect'] . '.receipt', $retained, LOCK_EX);
            }
        } elseif (($ledger[$reply['duplicateOf']] ?? null) !== $bytes) {
            exit(3);
        }
    }
    if ($reply['status'] === 0) {
        fclose($connection);
        continue;
    }
    if ($reply['status'] === -1) {
        usleep(3_200_000);
        fclose($connection);
        continue;
    }
    $body = $reply['body'];
    $response = 'HTTP/1.1 ' . $reply['status'] . " Fixture\r\nContent-Type: application/json\r\n"
        . "Content-Length: " . strlen($body) . "\r\nConnection: close\r\n"
        . "Cache-Control: no-store\r\nX-Vat-Environment: " . ($reply['environment'] ?? 'production') . "\r\n";
    if (isset($reply['retryAfter'])) {
        $response .= "Retry-After: " . $reply['retryAfter'] . "\r\n";
    }
    if (isset($reply['requestId'])) {
        $response .= "X-Request-Id: " . $reply['requestId'] . "\r\n";
    }
    if ($reply['status'] === 307) {
        $response .= "Location: /must-not-follow\r\n";
    }
    @fwrite($connection, $response . "\r\n" . $body);
    fclose($connection);
}
fclose($server);
