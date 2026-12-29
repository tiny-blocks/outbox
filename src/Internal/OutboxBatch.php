<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Statement;
use TinyBlocks\Outbox\Exceptions\DuplicateAggregateVersion;
use TinyBlocks\Outbox\Exceptions\DuplicateOutboxEvent;
use TinyBlocks\Outbox\Schema\UniqueConstraint;

final readonly class OutboxBatch
{
    private const int MAXIMUM_ROWS = 100;
    private const int MAXIMUM_BYTES = 1_048_576;

    /**
     * @param non-empty-list<OutboxMessage> $messages
     */
    private function __construct(private OutboxMessage $last, private int $bytes, private array $messages)
    {
    }

    public static function startingWith(OutboxMessage $message): OutboxBatch
    {
        return new OutboxBatch(last: $message, bytes: $message->bytes(), messages: [$message]);
    }

    public function rows(): int
    {
        return count($this->messages);
    }

    public function with(OutboxMessage $message): OutboxBatch
    {
        return new OutboxBatch(
            last: $message,
            bytes: ($this->bytes + $message->bytes()),
            messages: [...$this->messages, $message]
        );
    }

    public function accepts(OutboxMessage $message): bool
    {
        return $this->rows() < self::MAXIMUM_ROWS
            && ($this->bytes + $message->bytes()) <= self::MAXIMUM_BYTES
            && $message->follows(previous: $this->last);
    }

    public function conflictOver(
        UniqueConstraintViolationException $violation,
        UniqueConstraint $uniqueConstraint
    ): DuplicateAggregateVersion|DuplicateOutboxEvent {
        return $this->messages[0]->conflictUpTo(
            last: $this->last,
            violation: $violation,
            uniqueConstraint: $uniqueConstraint
        );
    }

    public function insertThrough(Statement $statement): void
    {
        foreach ($this->messages as $row => $message) {
            $message->bindTo(row: $row, statement: $statement);
        }

        $statement->executeStatement();
    }
}
