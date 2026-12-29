<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Generator;
use IteratorAggregate;

/**
 * @implements IteratorAggregate<int, OutboxBatch>
 */
final readonly class OutboxBatches implements IteratorAggregate
{
    /**
     * @param list<OutboxMessage> $messages
     */
    public function __construct(private array $messages)
    {
    }

    /**
     * @return Generator<int, OutboxBatch>
     */
    public function getIterator(): Generator
    {
        $messages = $this->messages;
        $first = array_shift($messages);

        if (is_null($first)) {
            return;
        }

        $batch = OutboxBatch::startingWith(message: $first);

        foreach ($messages as $message) {
            if ($batch->accepts(message: $message)) {
                $batch = $batch->with(message: $message);
                continue;
            }

            yield $batch;
            $batch = OutboxBatch::startingWith(message: $message);
        }

        yield $batch;
    }
}
