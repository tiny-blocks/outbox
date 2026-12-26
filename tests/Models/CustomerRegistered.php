<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use TinyBlocks\BuildingBlocks\Event\DomainEvent;
use TinyBlocks\BuildingBlocks\Event\DomainEventBehavior;
use TinyBlocks\Mapper\Transient;

final readonly class CustomerRegistered implements DomainEvent
{
    use DomainEventBehavior;

    public function __construct(
        public string $name,
        private string $segment,
        #[Transient] private string $document
    ) {
    }

    public function eventType(): string
    {
        return 'CustomerRegistered';
    }
}
