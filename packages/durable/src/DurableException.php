<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use RuntimeException;

/** Report a stable reason without linking driver or payload-bearing exceptions. */
final class DurableException extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
