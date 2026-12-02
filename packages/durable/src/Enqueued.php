<?php

declare(strict_types=1);

namespace VatEngine\Durable;

final readonly class Enqueued
{
    /** @internal */
    public function __construct(
        public string $jobId,
        public string $state,
        public bool $duplicate,
        public bool $provisional,
    ) {
    }
}
