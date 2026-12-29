<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use TinyBlocks\BuildingBlocks\Event\DomainEvent;
use TinyBlocks\BuildingBlocks\Event\DomainEventBehavior;
use TinyBlocks\Uuid\Uuid;

final readonly class ProductReserved implements DomainEvent
{
    use DomainEventBehavior;

    public function __construct(public int $quantity, public Uuid $productId)
    {
    }

    public function eventType(): string
    {
        return 'ProductReserved';
    }
}
