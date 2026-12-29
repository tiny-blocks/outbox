<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Schema;

/**
 * The table of the inbox: its name, its columns, and how the identifier of the event is stored.
 */
final readonly class InboxTableLayout
{
    private function __construct(
        public IdentityColumn $eventId,
        public string $producer,
        public string $eventType,
        public string $tableName
    ) {
    }

    /**
     * Creates an InboxTableLayout using the default table and column names, with a binary identifier.
     *
     * @return InboxTableLayout The default table layout.
     */
    public static function default(): InboxTableLayout
    {
        return new InboxTableLayout(
            eventId: IdentityColumnType::BINARY->toColumn(name: 'event_id'),
            producer: 'producer',
            eventType: 'event_type',
            tableName: 'inbox_events'
        );
    }

    /**
     * Returns a copy of the InboxTableLayout with the event id column replaced.
     *
     * @param string $name The event id column name.
     * @param IdentityColumnType $type The identity storage type.
     * @return InboxTableLayout The copy with the given column.
     */
    public function withEventId(string $name, IdentityColumnType $type): InboxTableLayout
    {
        return clone($this, ['eventId' => $type->toColumn(name: $name)]);
    }

    /**
     * Returns a copy of the InboxTableLayout with the producer column replaced.
     *
     * @param string $name The producer column name.
     * @return InboxTableLayout The copy with the given column.
     */
    public function withProducer(string $name): InboxTableLayout
    {
        return clone($this, ['producer' => $name]);
    }

    /**
     * Returns a copy of the InboxTableLayout with the event type column replaced.
     *
     * @param string $name The event type column name.
     * @return InboxTableLayout The copy with the given column.
     */
    public function withEventType(string $name): InboxTableLayout
    {
        return clone($this, ['eventType' => $name]);
    }

    /**
     * Returns a copy of the InboxTableLayout with the table name replaced.
     *
     * @param string $tableName The physical inbox table name.
     * @return InboxTableLayout The copy with the given name.
     */
    public function withTableName(string $tableName): InboxTableLayout
    {
        return clone($this, ['tableName' => $tableName]);
    }
}
