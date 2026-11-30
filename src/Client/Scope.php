<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Client;

enum Scope: string
{
    case Full = 'full';
    case ReadOnly = 'read-only';
    case CalculateOnly = 'calculate-only';
    case ClassificationResolve = 'classification-resolve';
}
