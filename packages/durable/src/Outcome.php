<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use SensitiveParameter;
use stdClass;

/** @internal A failure's uncertainty and permission to retry are independent. */
final readonly class Outcome
{
    public function __construct(
        public string $reason,
        public bool $uncertain = false,
        public ?int $retryDelayMs = null,
        #[SensitiveParameter] public ?stdClass $receipt = null,
    ) {
    }

    /** @return array{reason: string} */
    public function __debugInfo(): array
    {
        return ['reason' => $this->reason];
    }
}
