<?php

declare(strict_types=1);

$settings = json_decode(base64_decode($argv[1], true) ?: '{}', true, flags: JSON_THROW_ON_ERROR);
$options = isset($settings['certificate']) ? [
    'ssl' => ['local_cert' => $settings['certificate'], 'local_pk' => $settings['key']],
] : [];
$server = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create($options));
if ($server === false) {
    exit(1);
}
echo stream_socket_get_name($server, false), "\n";
flush();

$seen = 0;
while (($client = @stream_socket_accept($server, $seen === 0 ? 4.0 : 0.25)) !== false) {
    ++$seen;
    stream_set_timeout($client, 3);
    if ($settings['mode'] === 'connect-stall') {
        usleep(1_600_000);
        fclose($client);
        continue;
    }
    if ($settings['mode'] === 'plain') {
        $hello = stream_socket_recvfrom($client, 4096);
        echo json_encode(['non-http', [], base64_encode($hello === false ? '' : $hello)], JSON_THROW_ON_ERROR), "\n";
        flush();
        @fwrite($client, "HTTP/1.1 400 Bad Request\r\nContent-Length: 0\r\n\r\n");
        fclose($client);
        continue;
    }
    if ($options !== [] && !@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        fclose($client);
        continue;
    }
    $start = fgets($client);
    if ($start === false) {
        fclose($client);
        continue;
    }
    $headers = [];
    while (($line = fgets($client)) !== false && $line !== "\r\n") {
        [$name, $value] = explode(':', $line, 2);
        $headers[strtolower($name)] = trim($value);
    }
    $remaining = (int) ($headers['content-length'] ?? 0);
    $body = $remaining > 0 ? stream_get_contents($client, $remaining) : '';
    echo json_encode([trim($start), $headers, base64_encode($body === false ? '' : $body)], JSON_THROW_ON_ERROR), "\n";
    flush();
    if ($settings['mode'] === 'response-stall') {
        fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 9\r\n\r\nx");
        usleep(1_600_000);
    } elseif ($settings['reply'] !== '') {
        @fwrite($client, base64_decode($settings['reply'], true) ?: '');
    }
    fclose($client);
}
fclose($server);
