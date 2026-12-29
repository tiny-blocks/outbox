<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Exceptions;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use RuntimeException;
use Stringable;
use TinyBlocks\Uuid\Uuid;

/**
 * Raised when the outbox already has an event with the same id.
 *
 * <p>The records of one aggregate are inserted together, so the database refuses all of them at once. The message then
 * names the first and the last id of those records, and the previous exception has the message of the database, which
 * may cut the repeated one short.</p>
 */
final class DuplicateOutboxEvent extends RuntimeException
{
    /**
     * Creates a DuplicateOutboxEvent from the conflicting record id.
     *
     * @param string|int|Stringable|Uuid $eventId The id of the record that already exists in the outbox.
     * @param UniqueConstraintViolationException $previous The driver-level violation that triggered the failure.
     * @return DuplicateOutboxEvent The created instance.
     */
    public static function forRecord(
        string|int|Stringable|Uuid $eventId,
        UniqueConstraintViolationException $previous
    ): DuplicateOutboxEvent {
        $template = 'Event with id <%s> already exists in outbox.';

        $id = $eventId instanceof Uuid ? $eventId->toString() : (string)$eventId;

        return new DuplicateOutboxEvent(message: sprintf($template, $id), previous: $previous);
    }

    /**
     * Creates a DuplicateOutboxEvent from the ids of the records that were refused together.
     *
     * @param UniqueConstraintViolationException $previous The driver-level violation that triggered the failure.
     * @param string $firstEventId The id of the first refused record.
     * @param string $lastEventId The id of the last refused record.
     * @return DuplicateOutboxEvent The created instance.
     */
    public static function forRecords(
        UniqueConstraintViolationException $previous,
        string $firstEventId,
        string $lastEventId
    ): DuplicateOutboxEvent {
        if ($firstEventId === $lastEventId) {
            return DuplicateOutboxEvent::forRecord(eventId: $firstEventId, previous: $previous);
        }

        $template = 'One of the events from id <%s> to id <%s> already exists in outbox.';

        return new DuplicateOutboxEvent(
            message: sprintf($template, $firstEventId, $lastEventId),
            previous: $previous
        );
    }
}
