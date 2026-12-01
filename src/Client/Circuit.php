<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Client;

/** @internal One failure domain per client destination and credential generation. */
final class Circuit
{
    private int $failures = 0;
    private int $openUntil = 0;
    private bool $probing = false;
    private int $generation = 0;

    public function __construct(private readonly ResilienceOptions $options)
    {
    }

    /** @return array{ticket: int, probe: bool} */
    public function admit(): array
    {
        if ($this->probing || hrtime(true) < $this->openUntil) {
            throw new ClientException('circuit_open');
        }
        if ($this->openUntil !== 0) {
            $this->probing = true;
        }

        return ['ticket' => $this->generation, 'probe' => $this->probing];
    }

    public function current(int $ticket): bool
    {
        return $ticket === $this->generation;
    }

    /** @param 'healthy'|'failure'|'neutral' $health */
    public function finish(int $ticket, string $health): ?string
    {
        if (!$this->current($ticket)) {
            return null;
        }
        if ($health === 'healthy') {
            $this->failures = 0;
            if ($this->probing) {
                ++$this->generation;
                $this->probing = false;
                $this->openUntil = 0;
                return 'circuit_closed';
            }

            return null;
        }
        if ($this->probing || ($health === 'failure' && ++$this->failures >= $this->options->failureThreshold)) {
            ++$this->generation;
            $this->probing = false;
            $this->openUntil = hrtime(true) + $this->options->cooldownMs * 1_000_000;
            return 'circuit_open';
        }
        return null;
    }
}
