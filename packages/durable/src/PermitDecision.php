<?php

declare(strict_types=1);

namespace VatEngine\Durable;

/** @internal Nonterminal result committed without issuing dispatch authority. */
enum PermitDecision
{
    case WaitingPredecessor;
}
