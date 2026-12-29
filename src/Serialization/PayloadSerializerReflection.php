<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Serialization;

use TinyBlocks\BuildingBlocks\Event\IntegrationEventRecord;
use TinyBlocks\Mapper\Mapper;
use TinyBlocks\Outbox\Internal\EventSerializer;

/**
 * Reflection-based payload serializer that supports every integration event.
 */
final readonly class PayloadSerializerReflection implements PayloadSerializer
{
    private EventSerializer $eventSerializer;

    public function __construct()
    {
        $this->eventSerializer = EventSerializer::default();
    }

    public function supports(IntegrationEventRecord $record): bool
    {
        return true;
    }

    public function serialize(IntegrationEventRecord $record): SerializedPayload
    {
        return $this->eventSerializer->serialize(event: $record->event);
    }

    /**
     * Returns a copy of the PayloadSerializerReflection that writes the events with the given mapper.
     *
     * <p>The naming of the mapper gives the keys, and its mappings write the values inside the event. The event
     * itself is always a JSON object keyed by property name, so a mapping registered for its class, or for an
     * interface that it implements, is replaced. Only the field of a <code>Subtype</code> is still written.</p>
     *
     * <p>A UUID and a <code>DateInterval</code> keep their text, unless the mapper has a mapping for them.</p>
     *
     * @param Mapper $mapper The mapper that writes the properties of the events.
     * @return PayloadSerializerReflection The copy that uses the mapper.
     */
    public function withMapper(Mapper $mapper): PayloadSerializerReflection
    {
        return clone($this, ['eventSerializer' => $this->eventSerializer->withMapper(mapper: $mapper)]);
    }

    /**
     * Returns a copy of the PayloadSerializerReflection that leaves out the properties whose value is null.
     *
     * <p>It applies to the objects inside the event too, and an event that has only nulls is written as
     * <code>{}</code>.</p>
     *
     * @return PayloadSerializerReflection The copy that omits the nulls.
     */
    public function omittingNulls(): PayloadSerializerReflection
    {
        return clone($this, ['eventSerializer' => $this->eventSerializer->omittingNulls()]);
    }

    /**
     * Returns a copy of the PayloadSerializerReflection that writes native dates with their microseconds.
     *
     * <p>By default, a <code>DateTimeInterface</code> property is written in seconds, such as
     * <code>2026-02-13T08:49:44+00:00</code>. The copy writes
     * <code>2026-02-13T08:49:44.931408+00:00</code>, so make sure the consumers read that format. The same goes for
     * the <code>Instant</code> and the <code>Period</code> of <code>tiny-blocks/time</code>.</p>
     *
     * @return PayloadSerializerReflection The copy that keeps the microseconds.
     */
    public function preservingMicroseconds(): PayloadSerializerReflection
    {
        return clone($this, ['eventSerializer' => $this->eventSerializer->preservingMicroseconds()]);
    }
}
