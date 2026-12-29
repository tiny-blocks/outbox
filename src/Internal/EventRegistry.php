<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use TinyBlocks\Outbox\Exceptions\EventAlreadyProcessed;

final class EventRegistry
{
    /** @var array<string, array<string, string>> */
    private array $events = [];

    public function add(string $eventId, string $producer, string $eventType): void
    {
        if (isset($this->events[$producer][$eventId])) {
            throw EventAlreadyProcessed::from(eventId: $eventId, producer: $producer);
        }

        $this->events[$producer][$eventId] = $eventType;
    }
}
