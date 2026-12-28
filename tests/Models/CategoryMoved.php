<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use TinyBlocks\BuildingBlocks\Event\DomainEvent;
use TinyBlocks\BuildingBlocks\Event\DomainEventBehavior;

final readonly class CategoryMoved implements DomainEvent
{
    use DomainEventBehavior;

    public function __construct(public Category $category)
    {
    }

    public function eventType(): string
    {
        return 'CategoryMoved';
    }
}
