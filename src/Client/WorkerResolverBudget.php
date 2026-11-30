<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Client;

use Closure;
use VatEngine\Sdk\Transport\Failure;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\TransportException;

/** @internal Process-lifetime guard for supervised single-threaded CLI workers. */
final class WorkerResolverBudget
{
    private const LIMIT = 8;
    private static int $outstanding = 0;
    private static bool $active = false;

    public static function assertSupported(): void
    {
        if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux') {
            throw new ClientException('unsupported_resolver_worker');
        }
    }

    /** @param Closure(): Response $send */
    public static function dispatch(Closure $send): Response
    {
        if (self::$outstanding >= self::LIMIT) {
            throw new ClientException('resolver_budget_exhausted');
        }
        if (self::$active) {
            throw new ClientException('worker_dispatch_in_progress');
        }

        self::$active = true;
        try {
            return $send();
        } catch (TransportException $error) {
            // HTTP dispatch certainty cannot establish whether a native DNS lookup was started.
            $unresolved = [Failure::Deadline, Failure::Cancelled, Failure::Adapter, Failure::Network];
            if ($error->adapterEntered && in_array($error->failure, $unresolved, true)) {
                ++self::$outstanding;
            }
            throw $error;
        } finally {
            self::$active = false;
        }
    }
}
