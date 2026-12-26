<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox;

use Doctrine\DBAL\Connection;
use TinyBlocks\BuildingBlocks\Event\EventRecord;
use TinyBlocks\BuildingBlocks\Event\EventRecords;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslators;
use TinyBlocks\Outbox\Exceptions\OutboxRequiresActiveTransaction;
use TinyBlocks\Outbox\Internal\EventSerializer;
use TinyBlocks\Outbox\Internal\OutboxWriter;
use TinyBlocks\Outbox\Schema\TableLayout;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;

final readonly class DoctrineOutboxRepository implements OutboxRepository
{
    private TableLayout $tableLayout;
    private OutboxWriter $writer;

    public function __construct(
        private Connection $connection,
        PayloadSerializers $serializers,
        IntegrationEventTranslators $translators,
        ?TableLayout $tableLayout = null
    ) {
        $this->tableLayout = ($tableLayout ?? TableLayout::default());
        $this->writer = new OutboxWriter(
            events: EventSerializer::default(),
            connection: $connection,
            serializers: $serializers,
            tableLayout: $this->tableLayout,
            translators: $translators
        );
    }

    public function push(EventRecords $records): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw OutboxRequiresActiveTransaction::asMissing();
        }

        $records->each(actions: function (EventRecord $eventRecord): void {
            $this->writer->write(eventRecord: $eventRecord);
        });
    }

    /**
     * Returns a copy of the DoctrineOutboxRepository that keeps the microseconds of native dates in the payload.
     *
     * <p>It applies to the events persisted without a translator, whose <code>DateTimeInterface</code> properties
     * are written in seconds by default. For integration events the choice belongs to the serializer, see
     * <code>PayloadSerializerReflection::preservingMicroseconds()</code>. The <code>occurred_at</code> column
     * always keeps the microseconds.</p>
     *
     * @return DoctrineOutboxRepository The copy that keeps the microseconds.
     */
    public function preservingMicroseconds(): DoctrineOutboxRepository
    {
        return clone($this, ['writer' => $this->writer->preservingMicroseconds()]);
    }
}
