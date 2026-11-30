<?php

declare(strict_types=1);

namespace VatEngine\Sdk;

use RuntimeException;

final class Platform
{
    public static function assertSupported(): void
    {
        if (PHP_INT_SIZE !== 8) {
            throw new RuntimeException('VAT Engine SDK requires a 64-bit PHP runtime.');
        }
    }
}
