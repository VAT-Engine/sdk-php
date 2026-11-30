<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Client;

enum Environment: string
{
    case Operational = 'production';
    case Sandbox = 'sandbox';

    public function policyName(): string
    {
        return $this === self::Operational ? 'operational' : 'sandbox';
    }
}
