<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Tests;

use Closure;
use RuntimeException;
use VatEngine\Sdk\Transport\Adapter;
use VatEngine\Sdk\Transport\BaseUrl;
use VatEngine\Sdk\Transport\Failure;
use VatEngine\Sdk\Transport\Invocation;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\TransportException;

final class ClientTestAdapter implements Adapter
{
    /** @var list<Request> */
    public array $requests = [];

    /** @param list<Response|Failure|Closure(Invocation): Response> $queue */
    public function __construct(private array $queue)
    {
    }

    public function isQualified(): bool
    {
        return true;
    }

    public function send(Request $request, BaseUrl $baseUrl, Invocation $invocation): Response
    {
        $this->requests[] = $request;
        $next = array_shift($this->queue);
        if ($next instanceof Failure) {
            throw new TransportException($next, true);
        }
        if ($next instanceof Closure) {
            return $next($invocation);
        }

        return $next ?? throw new RuntimeException('Unexpected dispatch.');
    }
}
