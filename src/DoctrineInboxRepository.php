<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use TinyBlocks\Outbox\Exceptions\EventAlreadyProcessed;
use TinyBlocks\Outbox\Exceptions\InboxRequiresActiveTransaction;
use TinyBlocks\Outbox\Internal\IdentityBinding;
use TinyBlocks\Outbox\Schema\InboxTableLayout;

/**
 * Registers the received events in the inbox table through a connection of Doctrine DBAL.
 */
final readonly class DoctrineInboxRepository implements InboxRepository
{
    private InboxTableLayout $tableLayout;

    public function __construct(private Connection $connection, ?InboxTableLayout $tableLayout = null)
    {
        $this->tableLayout = ($tableLayout ?? InboxTableLayout::default());
    }

    public function register(string $eventId, string $producer, string $eventType): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw InboxRequiresActiveTransaction::asMissing();
        }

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
