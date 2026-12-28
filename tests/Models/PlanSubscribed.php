<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use DateInterval;
use TinyBlocks\BuildingBlocks\Event\DomainEvent;
use TinyBlocks\BuildingBlocks\Event\DomainEventBehavior;

final readonly class PlanSubscribed implements DomainEvent
{
    use DomainEventBehavior;

    public function __construct(public DateInterval $term)
    {
    }

    public function eventType(): string
    {
        return 'PlanSubscribed';
    }
}
