<?php

declare(strict_types=1);

use VatEngine\Sdk\VatClient;

require __DIR__ . '/vendor/autoload.php';

$response = (new VatClient())->system()->health();
echo $response->status, ' ', $response->data->getStatus(), PHP_EOL;
