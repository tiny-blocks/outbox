<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox;

use TinyBlocks\BuildingBlocks\Event\EventRecords;
use TinyBlocks\Outbox\Internal\EventRecorder;

/**
 * OutboxRepository that keeps the records in memory, for the tests of the systems that use this library.
 *
 * <p>The records are kept exactly as received. Nothing is translated or serialized, no transaction is required, and a
 * repeated id or version is accepted, so <code>push()</code> raises none of the exceptions of the contract. What
 * reaches the table is only seen in a test on a database.</p>
 */
final readonly class InMemoryOutboxRepository implements OutboxRepository
{
    private function __construct(private EventRecorder $recorder)
    {
    }

    /**
     * Creates an InMemoryOutboxRepository without records.
     *
     * @return InMemoryOutboxRepository The created instance.
     */
    public static function create(): InMemoryOutboxRepository
    {
        return new InMemoryOutboxRepository(recorder: new EventRecorder());
    }

    public function push(EventRecords $records): void
    {
        $this->recorder->record(records: $records);
    }

    /**
     * Returns the records received so far.
     *
     * @return EventRecords The records of every push, in the order they were received.
     */
    public function records(): EventRecords
    {
        return $this->recorder->toEventRecords();
    }
}
