<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use Ramsey\Uuid\UuidInterface;
use TinyBlocks\BuildingBlocks\Event\DomainEvent;
use TinyBlocks\BuildingBlocks\Event\DomainEventBehavior;

final readonly class ProductReserved implements DomainEvent
{
    use DomainEventBehavior;

    public function __construct(public int $quantity, public UuidInterface $productId)
    {
    }

    public function eventType(): string
    {
        return 'ProductReserved';
    }
}
