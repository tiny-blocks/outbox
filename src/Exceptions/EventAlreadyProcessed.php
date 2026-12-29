<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Raised when the inbox already has the event, so its effect must not happen again.
 */
final class EventAlreadyProcessed extends RuntimeException
{
    private function __construct(
        public readonly string $eventId,
        ?Throwable $previous,
        public readonly string $producer
    ) {
        $template = 'Event with id <%s> from producer <%s> was already processed.';

        parent::__construct(message: sprintf($template, $eventId, $producer), previous: $previous);
    }

    /**
     * Creates an EventAlreadyProcessed from the repeated event.
     *
     * @param string $eventId The identifier that the producer gave to the event.
     * @param string $producer The name of the system that published the event.
     * @param Throwable|null $previous The violation reported by the database, or null.
     * @return EventAlreadyProcessed The created instance.
     */
    public static function from(string $eventId, string $producer, ?Throwable $previous = null): EventAlreadyProcessed
    {
        return new EventAlreadyProcessed(eventId: $eventId, previous: $previous, producer: $producer);
    }
}
