<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use TinyBlocks\BuildingBlocks\Event\IntegrationEvent;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventBehavior;

final readonly class ParcelNoted implements IntegrationEvent
{
    use IntegrationEventBehavior;

    public function __construct(public ?string $note)
    {
    }
}
