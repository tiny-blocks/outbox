<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use TinyBlocks\BuildingBlocks\Event\IntegrationEvent;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventBehavior;
use TinyBlocks\Time\Instant;
use TinyBlocks\Time\Period;

final readonly class SubscriptionRenewed implements IntegrationEvent
{
    use IntegrationEventBehavior;

    public function __construct(public Period $term, public Instant $renewedAt)
    {
    }
}
