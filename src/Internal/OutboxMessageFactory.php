<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use TinyBlocks\BuildingBlocks\Event\EventRecord;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventRecord;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslators;
use TinyBlocks\Outbox\Exceptions\PayloadSerializerNotConfigured;
use TinyBlocks\Outbox\Schema\Columns;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;

final readonly class OutboxMessageFactory
{
    public function __construct(
        private Columns $columns,
        private PayloadSerializers $serializers,
        private IntegrationEventTranslators $translators,
        private EventSerializer $eventSerializer
    ) {
    }

    public function messageOf(EventRecord $record): OutboxMessage
    {
        $translator = $this->translators->findFor(record: $record);

        if (is_null($translator)) {
            return OutboxMessage::from(
                record: $record,
                columns: $this->columns,
                payload: $this->eventSerializer->serialize(event: $record->event)
            );
        }

        $translated = IntegrationEventRecord::from(
            eventRecord: $record,
            integrationEvent: $translator->translate($record)
        );
        $serializer = $this->serializers->findFor(record: $translated);

        if (is_null($serializer)) {
            throw PayloadSerializerNotConfigured::forEventClass(eventClass: $translated->event::class);
        }

        return OutboxMessage::from(
            record: $translated,
            columns: $this->columns,
            payload: $serializer->serialize($translated)
        );
    }

    public function preservingMicroseconds(): OutboxMessageFactory
    {
        return clone($this, ['eventSerializer' => $this->eventSerializer->preservingMicroseconds()]);
    }
}
