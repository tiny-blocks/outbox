<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use TinyBlocks\BuildingBlocks\Event\EventRecord;
use TinyBlocks\BuildingBlocks\Event\EventRecords;

final class EventRecorder
{
    /** @var list<EventRecord> */
    private array $records = [];

    public function record(EventRecords $records): void
    {
        foreach ($records as $record) {
            $this->records[] = $record;
        }
    }

    public function toEventRecords(): EventRecords
    {
        return EventRecords::createFrom(elements: $this->records);
    }
}
