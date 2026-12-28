<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use TinyBlocks\BuildingBlocks\Event\DomainEvent;
use TinyBlocks\BuildingBlocks\Event\DomainEventBehavior;

final class DeliveryScheduled implements DomainEvent
{
    use DomainEventBehavior;

    public string $carrier;

    public function __construct(public readonly string $parcel)
    {
    }

    public function eventType(): string
    {
        return 'DeliveryScheduled';
    }
}
