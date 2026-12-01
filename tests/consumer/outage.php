<?php

declare(strict_types=1);

use VatEngine\Sdk\Client\ClientException;
use VatEngine\Sdk\Client\ResilienceOptions;
use VatEngine\Sdk\Transport\Adapter;
use VatEngine\Sdk\Transport\BaseUrl;
use VatEngine\Sdk\Transport\Invocation;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\VatClient;

require getcwd() . '/vendor/autoload.php';
require dirname(__DIR__) . '/support/replay-clock.php';

foreach ([120, 240] as $duration) {
    $adapter = new class implements Adapter {
        public int $calls = 0;
        public bool $recovered = false;

        public function isQualified(): bool
        {
            return true;
        }

        public function send(Request $request, BaseUrl $baseUrl, Invocation $invocation): Response
        {
            if ($request->target() !== '/health' || $request->headers() !== ['accept' => 'application/json']) {
                throw new RuntimeException('Unexpected outage probe request.');
            }
            ++$this->calls;
            return $this->recovered
                ? new Response(200, ['content-type' => ['application/json']], '{"status":"ok"}')
                : new Response(503, ['content-type' => ['application/json']], '{"error":"temporarily_unavailable"}');
        }
    };
    $transitions = [];
    $client = new VatClient(
        'synthetic-key-unused-on-health',
        new Transport(adapter: $adapter),
        resilience: new ResilienceOptions(
            timeoutMs: 1000,
            maxAttempts: 3,
            baseDelayMs: 1,
            maxDelayMs: 1,
            failureThreshold: 2,
            cooldownMs: 10_000,
        ),
        diagnostic: static function (array $event) use (&$transitions): void {
            if (str_starts_with($event['phase'], 'circuit_')) {
                $transitions[$event['phase']] = ($transitions[$event['phase']] ?? 0) + 1;
            }
        },
    );
    $requireFailure = static function (string $expected) use ($client): void {
        try {
            $client->system()->health();
            throw new RuntimeException('Outage probe unexpectedly succeeded.');
        } catch (ClientException $error) {
            if ($error->kind !== $expected) {
                throw new RuntimeException('Unexpected outage error kind.');
            }
        }
    };

    try {
        $requireFailure('server_error');
        $requireFailure('server_error');
        $requireFailure('circuit_open');
        $probes = 0;
        for ($second = 15; $second < $duration; $second += 15) {
            $GLOBALS['vatEngineTestClockOffsetNs'] = $second * 1_000_000_000;
            $requireFailure('server_error');
            for ($blocked = 0; $blocked < 31; ++$blocked) {
                $requireFailure('circuit_open');
            }
            ++$probes;
        }
        $GLOBALS['vatEngineTestClockOffsetNs'] = $duration * 1_000_000_000;
        $adapter->recovered = true;
        for ($read = 0; $read < 2; ++$read) {
            if ($client->system()->health()->data->getStatus() !== 'ok') {
                throw new RuntimeException('Packed client failed to recover.');
            }
        }
        $expectedTransitions = [
            'circuit_open' => $probes + 1,
            'circuit_half_open' => $probes + 1,
            'circuit_closed' => 1,
        ];
        if ($adapter->calls !== 6 + $probes + 2 || $transitions !== $expectedTransitions) {
            throw new RuntimeException('Outage recovery exceeded its dispatch or recovery probe budget.');
        }
    } finally {
        unset($GLOBALS['vatEngineTestClockOffsetNs']);
    }
    printf("Packed simulated %ds outage recovered with %d adapter dispatches\n", $duration, $adapter->calls);
}
