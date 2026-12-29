<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use DateInterval;
use DateTimeImmutable;
use TinyBlocks\BuildingBlocks\Event\IntegrationEvent;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventBehavior;
use TinyBlocks\Uuid\Uuid;

final readonly class ParcelReceived implements IntegrationEvent
{
    use IntegrationEventBehavior;

    public function __construct(
        public ?string $note,
        public Uuid $parcelId,
        public DateTimeImmutable $receivedAt,
        public DateInterval $storageLimit
    ) {
    }
}
