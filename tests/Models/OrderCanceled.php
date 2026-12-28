<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use TinyBlocks\BuildingBlocks\Event\DomainEvent;
use TinyBlocks\BuildingBlocks\Event\DomainEventBehavior;
use TinyBlocks\BuildingBlocks\Event\Revision;

final readonly class OrderCanceled implements DomainEvent
{
    use DomainEventBehavior;

    public function revision(): Revision
    {
        return Revision::of(value: 2);
    }

    public function eventType(): string
    {
        return 'OrderCanceled';
    }
}
