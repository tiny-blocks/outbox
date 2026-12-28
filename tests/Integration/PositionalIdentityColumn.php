<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Integration;

use TinyBlocks\Outbox\Schema\IdentityColumn;

final readonly class PositionalIdentityColumn implements IdentityColumn
{
    public function __construct(private string $name)
    {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function convert(mixed $invoiceNumber): string
    {
        return sprintf('INV-%05d', $invoiceNumber);
    }
}
