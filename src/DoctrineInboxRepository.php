<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox;

use Doctrine\DBAL\Connection;
use TinyBlocks\Outbox\Exceptions\InboxRequiresActiveTransaction;
use TinyBlocks\Outbox\Internal\InboxWriter;
use TinyBlocks\Outbox\Schema\InboxTableLayout;

/**
 * Registers the received events in the inbox table through a connection of Doctrine DBAL.
 */
final readonly class DoctrineInboxRepository implements InboxRepository
{
    private InboxWriter $writer;

    public function __construct(private Connection $connection, ?InboxTableLayout $tableLayout = null)
    {
        $this->writer = new InboxWriter(
            connection: $connection,
            tableLayout: ($tableLayout ?? InboxTableLayout::default())
        );
    }

    public function register(string $eventId, string $producer, string $eventType): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw InboxRequiresActiveTransaction::asMissing();
        }

        $this->writer->write(eventId: $eventId, producer: $producer, eventType: $eventType);
    }
}
