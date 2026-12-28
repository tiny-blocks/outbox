<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use DateInterval;
use DateTimeImmutable;
use Ramsey\Uuid\UuidInterface;
use TinyBlocks\BuildingBlocks\Event\IntegrationEvent;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventBehavior;

final readonly class ParcelReceived implements IntegrationEvent
{
    use IntegrationEventBehavior;

    public function __construct(
        public ?string $note,
        public UuidInterface $parcelId,
        public DateTimeImmutable $receivedAt,
        public DateInterval $storageLimit
    ) {
    }
}
