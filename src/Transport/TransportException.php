<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Transport;

use RuntimeException;

final class TransportException extends RuntimeException
{
    public function __construct(
        public readonly Failure $failure,
        public readonly bool $possiblyDispatched = false,
        public readonly bool $adapterEntered = false,
    ) {
        $message = match ($failure) {
            Failure::CurlUnavailable =>
                'Reference adapter requires ext-curl, libcurl 7.87+, HTTPS and asynchronous DNS.',
            Failure::UnsupportedWebProfile => 'Reference adapter requires an independently qualified web runtime.',
            default => $failure->value,
        };
        parent::__construct('VAT Engine HTTP transport: ' . $message);
    }
}
