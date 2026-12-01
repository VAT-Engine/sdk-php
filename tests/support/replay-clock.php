<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Client;

/** Advance the client clock in controlled tests without a wall-clock wait. */
function hrtime(bool $asNumber): int|float|array|false
{
    $time = \hrtime($asNumber);

    return is_int($time) ? $time + (int) ($GLOBALS['vatEngineTestClockOffsetNs'] ?? 0) : $time;
}
