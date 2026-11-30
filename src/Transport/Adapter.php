<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Transport;

use SensitiveParameter;

/** Explicitly injected application HTTP boundary. See MD/ARCHITECTURE.md for qualification criteria. */
interface Adapter
{
    /**
     * Attest that the configured adapter satisfies all mandatory guarantees.
     *
     * Return false if TLS/hostname verification, the resolved destination, credential isolation,
     * no redirect/replay, response framing, byte/header bounds, cancellation or deadlines cannot
     * be established for this configuration.
     */
    public function isQualified(): bool;

    public function send(
        #[SensitiveParameter] Request $request,
        #[SensitiveParameter] BaseUrl $baseUrl,
        #[SensitiveParameter] Invocation $invocation,
    ): Response;
}
