<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use TinyBlocks\Outbox\Exceptions\EventAlreadyProcessed;
use TinyBlocks\Outbox\Schema\InboxTableLayout;

final readonly class InboxWriter
{
    public function __construct(private Connection $connection, private InboxTableLayout $tableLayout)
    {
    }

    public function write(string $eventId, string $producer, string $eventType): void
    {
        $template = 'INSERT INTO %s (%s, %s, %s) VALUES (?, ?, ?)';
        $identity = IdentityBinding::of(value: $eventId, column: $this->tableLayout->eventId);

        try {
            $this->connection->executeStatement(
                sql: sprintf(
                    $template,
                    $this->tableLayout->tableName,
                    $this->tableLayout->eventId->name(),
                    $this->tableLayout->producer,
                    $this->tableLayout->eventType
                ),
                params: [$identity->value, $producer, $eventType],
                types: [$identity->type]
            );
        } catch (UniqueConstraintViolationException $violation) {
            throw EventAlreadyProcessed::from(eventId: $eventId, producer: $producer, previous: $violation);
        }
    }
}
