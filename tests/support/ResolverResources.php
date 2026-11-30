<?php

declare(strict_types=1);

use VatEngine\Sdk\Transport\Failure;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\Transport\TransportException;

/** @return array{threads: int, fds: int, rssKiB: int, anonymousKiB: int, virtualKiB: int} */
function resources(): array
{
    $tasks = scandir('/proc/self/task');
    $descriptors = scandir('/proc/self/fd');
    $status = file_get_contents('/proc/self/status');
    if ($tasks === false || $descriptors === false || $status === false) {
        throw new RuntimeException('The lifecycle probe requires Linux procfs.');
    }
    $memory = [];
    foreach (['VmRSS', 'RssAnon', 'VmSize'] as $name) {
        if (!preg_match('/^' . $name . ':\s+(\d+) kB$/m', $status, $match)) {
            throw new RuntimeException('The lifecycle probe could not read process memory.');
        }
        $memory[$name] = (int) $match[1];
    }

    return [
        'threads' => count($tasks) - 2,
        // Discount the descriptor opened by scandir itself.
        'fds' => count($descriptors) - 3,
        'rssKiB' => $memory['VmRSS'],
        'anonymousKiB' => $memory['RssAnon'],
        'virtualKiB' => $memory['VmSize'],
    ];
}

function reportResources(int $cycle, string $phase, int $outstanding, array $resources): void
{
    printf("%s\n", json_encode([
        'cycle' => $cycle, 'phase' => $phase, 'outstanding' => $outstanding, ...$resources,
    ], JSON_THROW_ON_ERROR));
}

function resolverEvents(string $events): string
{
    $contents = file_get_contents($events);
    if ($contents === false) {
        throw new RuntimeException('Cannot read the synthetic resolver ledger.');
    }

    return $contents;
}

function expectFailure(Transport $transport, Request $request, Failure $expected, ?Closure $cancel = null): float
{
    $start = hrtime(true);
    try {
        $transport->send($request, $cancel);
    } catch (TransportException $error) {
        $elapsed = (hrtime(true) - $start) / 1e6;
        if ($error->failure === $expected) {
            return $elapsed;
        }
        throw new RuntimeException('Unexpected transport outcome in the resolver probe: ' . $error->failure->value);
    }
    throw new RuntimeException('The stalled synthetic resolver unexpectedly succeeded.');
}

function verifyCleanup(string $events, int $expected, array $baseline): array
{
    $deadline = hrtime(true) + 3_000_000_000;
    do {
        $snapshot = resources();
        if (
            $snapshot['threads'] === $baseline['threads'] && $snapshot['fds'] === $baseline['fds']
            && resolverEvents($events) === str_repeat('S', $expected) . str_repeat('E', $expected)
        ) {
            return $snapshot;
        }
        usleep(10_000);
    } while (hrtime(true) < $deadline);

    throw new RuntimeException('The synthetic resolver threads or file descriptors did not return to baseline.');
}
