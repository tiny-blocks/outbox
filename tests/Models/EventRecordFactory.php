<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use TinyBlocks\BuildingBlocks\Aggregate\AggregateVersion;
use TinyBlocks\BuildingBlocks\Event\DomainEvent;
use TinyBlocks\BuildingBlocks\Event\EventRecord;
use TinyBlocks\BuildingBlocks\Utc;
use TinyBlocks\Uuid\Uuid;
use TinyBlocks\Uuid\UuidV7;

final readonly class EventRecordFactory
{
    private function __construct()
    {
    }

    public static function create(
        DomainEvent $event,
        string $aggregateType,
        ?Uuid $id = null,
        ?Utc $occurredAt = null,
        ?string $aggregateId = null,
        ?AggregateVersion $aggregateVersion = null
    ): EventRecord {
        return EventRecord::from(
            event: $event,
            aggregateId: new OrderId(value: ($aggregateId ?? UuidV7::generate()->toString())),
            aggregateType: $aggregateType,
            aggregateVersion: ($aggregateVersion ?? AggregateVersion::first()),
            id: $id,
            occurredAt: $occurredAt
        );
    }
}
