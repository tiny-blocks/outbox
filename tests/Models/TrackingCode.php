<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use Stringable;

final readonly class TrackingCode implements Stringable
{
    public function __construct(private string $code)
    {
    }

    public function __toString(): string
    {
        return $this->code;
    }
}
