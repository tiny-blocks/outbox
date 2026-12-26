<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Integration;

use TinyBlocks\Outbox\Schema\IdentityColumn;

final readonly class JsonIdentityColumn implements IdentityColumn
{
    public function __construct(private string $name)
    {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function convert(mixed $identityValue): string
    {
        return json_encode($identityValue, JSON_THROW_ON_ERROR);
    }
}
