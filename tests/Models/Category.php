<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

final class Category
{
    public ?Category $parent = null;

    public function __construct(public readonly string $name)
    {
    }
}
