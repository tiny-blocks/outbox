<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox;

use TinyBlocks\Outbox\Exceptions\EventAlreadyProcessed;
use TinyBlocks\Outbox\Exceptions\IdentityIsNotUuid;
use TinyBlocks\Outbox\Exceptions\InboxRequiresActiveTransaction;

/**
 * Consumer-side contract: registers the received events, so a repeated one takes effect only once.
 *
 * <p>The implementation must not open or commit a transaction. The event is registered in the transaction of its
 * effect, so both are committed or lost together.</p>
 */
interface InboxRepository
{
    /**
     * Registers an event as processed, as part of the caller's open transaction.
     *
     * <p>Call it before the effect of the event, and roll back when it throws. When two consumers receive the same
     * event at the same time, the second one waits for the transaction of the first.</p>
     *
     * @param string $eventId The identifier that the producer gave to the event.
     * @param string $producer The name of the system that published the event.
     * @param string $eventType The name of the event.
     * @throws IdentityIsNotUuid When the identifier is not a UUID and its column is binary.
     * @throws EventAlreadyProcessed When the event was registered before.
     * @throws InboxRequiresActiveTransaction When called outside an active transaction.
     */
    public function register(string $eventId, string $producer, string $eventType): void;
}
