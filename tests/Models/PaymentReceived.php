<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use DateTimeImmutable;
use TinyBlocks\BuildingBlocks\Event\DomainEvent;
use TinyBlocks\BuildingBlocks\Event\DomainEventBehavior;

final readonly class PaymentReceived implements DomainEvent
{
    use DomainEventBehavior;

    public function __construct(public DateTimeImmutable $receivedAt)
    {
    }

    public function eventType(): string
    {
        return 'PaymentReceived';
    }
}
