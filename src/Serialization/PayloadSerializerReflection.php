<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Serialization;

use TinyBlocks\BuildingBlocks\Event\IntegrationEventRecord;
use TinyBlocks\Outbox\Internal\EventSerializer;

/**
 * Reflection-based payload serializer that supports every integration event.
 */
final readonly class PayloadSerializerReflection implements PayloadSerializer
{
    private EventSerializer $events;

    public function __construct()
    {
        $this->events = EventSerializer::default();
    }

    public function supports(IntegrationEventRecord $record): bool
    {
        return true;
    }

    public function serialize(IntegrationEventRecord $record): SerializedPayload
    {
        return $this->events->serialize(event: $record->event);
    }

    /**
     * Returns a copy of the PayloadSerializerReflection that writes native dates with their microseconds.
     *
     * <p>By default a <code>DateTimeInterface</code> property is written in seconds, such as
     * <code>2026-02-13T08:49:44+00:00</code>. The copy writes
     * <code>2026-02-13T08:49:44.931408+00:00</code>, so make sure the consumers read that format.</p>
     *
     * @return PayloadSerializerReflection The copy that keeps the microseconds.
     */
    public function preservingMicroseconds(): PayloadSerializerReflection
    {
        return clone($this, ['events' => EventSerializer::preservingMicroseconds()]);
    }
}
