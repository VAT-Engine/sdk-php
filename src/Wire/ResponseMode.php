<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Wire;

/** @internal */
enum ResponseMode
{
    case Strict;

    // Informational reads may expose an unfamiliar enum as an opaque string.
    case Informational;
}
