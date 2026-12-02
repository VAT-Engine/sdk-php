<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use SensitiveParameter;

interface Storage
{
    public function enroll(#[SensitiveParameter] Binding $binding): void;

    public function enqueue(#[SensitiveParameter] Binding $binding, #[SensitiveParameter] SupplyIntent $intent): Enqueued;
}
