<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

final readonly class Money
{
    public function __construct(public int $cents, public string $currency)
    {
    }
}
