<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Transport;

use Closure;
use SensitiveParameter;
use Throwable;
use VatEngine\Sdk\Platform;

final readonly class Transport
{
    private BaseUrl $baseUrl;
    private Adapter $adapter;
    private Options $options;

    public function __construct(
        #[SensitiveParameter] mixed $baseUrl = 'https://api.vat-engine.app',
        #[SensitiveParameter] ?Adapter $adapter = null,
        ?Options $options = null,
    ) {
        Platform::assertSupported();
        $this->baseUrl = new BaseUrl($baseUrl);
        $this->options = $options ?? new Options();
        $this->adapter = $adapter ?? new CurlAdapter();
        $this->assertQualified();
    }

    public function destination(): string
    {
        return $this->baseUrl->identity();
    }

    /** @internal Web admission is restricted to the verified reference adapter. */
    public function hasBoundedWebResolver(): bool
    {
        return $this->adapter instanceof CurlAdapter && WebResolverProfile::isSupported();
    }

    /** @param ?Closure(): bool $isCancelled Cooperative synchronous cancellation poll. */
    public function send(
        #[SensitiveParameter] Request $request,
        #[SensitiveParameter] ?Closure $isCancelled = null,
        ?int $deadlineNs = null,
    ): Response {
        $invocation = new Invocation($this->options, $isCancelled, $deadlineNs);
        $this->baseUrl->resolve($request);
        $abort = $invocation->abortReason();
        if ($abort !== null) {
            throw new TransportException($abort);
        }
        $this->assertQualified();
        $abort = $invocation->abortReason();
        if ($abort !== null) {
            throw new TransportException($abort);
        }
        try {
            $response = $this->adapter->send($request, $this->baseUrl, $invocation);
        } catch (TransportException $error) {
            // Use current sanitized metadata only, even when an application adapter throws.
            throw new TransportException($error->failure, $error->possiblyDispatched, true);
        } catch (Throwable) {
            throw new TransportException(Failure::Adapter, true, true);
        }
        $abort = $invocation->abortReason();
        if ($abort !== null) {
            throw new TransportException($abort, true, true);
        }
        if ($response->status >= 300 && $response->status < 400 && $response->status !== 304) {
            throw new TransportException(Failure::Redirect, true);
        }
        if ($response->status < 200 || $response->status >= 600) {
            throw new TransportException(Failure::Malformed, true);
        }
        if (strlen($response->body()) > $this->options->maxResponseBytes) {
            throw new TransportException(Failure::BodyLimit, true);
        }

        return $response;
    }

    private function assertQualified(): void
    {
        try {
            $qualified = $this->adapter->isQualified();
        } catch (Throwable) {
            $qualified = false;
        }
        if (!$qualified) {
            throw new TransportException(Failure::Configuration);
        }
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }
}
