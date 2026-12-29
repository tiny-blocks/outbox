<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox;

use TinyBlocks\Outbox\Internal\EventRegistry;

/**
 * InboxRepository that keeps the registered events in memory, for the tests of the systems that use this library.
 *
 * <p>A repeated event is refused, as on a database. No transaction is required, so an event stays registered when its
 * effect fails, and any text is accepted as the identifier.</p>
 */
final readonly class InMemoryInboxRepository implements InboxRepository
{
    private function __construct(private EventRegistry $registry)
    {
    }

    /**
     * Creates an InMemoryInboxRepository without events.
     *
     * @return InMemoryInboxRepository The created instance.
     */
    public static function create(): InMemoryInboxRepository
    {
        return new InMemoryInboxRepository(registry: new EventRegistry());
    }

    public function register(string $eventId, string $producer, string $eventType): void
    {
        $this->registry->add(eventId: $eventId, producer: $producer, eventType: $eventType);
    }
}
