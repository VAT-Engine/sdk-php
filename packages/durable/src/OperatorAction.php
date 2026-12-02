<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use SensitiveParameter;

/** An opaque audited action. The application owns actor authorization and the private evidence. */
final readonly class OperatorAction
{
    public string $id;
    public string $actorId;
    public string $evidenceId;

    public function __construct(
        mixed $id,
        #[SensitiveParameter] mixed $actorId,
        #[SensitiveParameter] mixed $evidenceId,
    ) {
        foreach ([$id, $actorId, $evidenceId] as $value) {
            if (!is_string($value) || !SupplyIntent::isJobId($value)) {
                throw new DurableException('operation_conflict');
            }
        }
        $this->id = $id;
        $this->actorId = $actorId;
        $this->evidenceId = $evidenceId;
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }
}
