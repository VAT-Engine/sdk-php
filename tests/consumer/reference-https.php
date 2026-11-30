<?php

declare(strict_types=1);

use VatEngine\Sdk\Client\Client;
use VatEngine\Sdk\Transport\CurlAdapter;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\Transport;

require getcwd() . '/vendor/autoload.php';
require dirname(__DIR__) . '/support/LoopbackHttpsPeer.php';

verifyLoopbackHttps(
    getcwd(),
    '127.0.0.1',
    static fn (string $url, string $certificate): Response =>
        (new Client(new Transport($url, new CurlAdapter($certificate))))->request(
            'GET /health',
            new Request('GET', '/health'),
        ),
);
printf("Installed reference cURL adapter passed verified loopback HTTPS on PHP %s\n", PHP_VERSION);
