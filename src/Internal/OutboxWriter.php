<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Doctrine\DBAL\Connection;
use TinyBlocks\BuildingBlocks\Event\EventRecords;
use TinyBlocks\Outbox\Schema\TableLayout;

final readonly class OutboxWriter
{
    public function __construct(
        private Connection $connection,
        private TableLayout $tableLayout,
        private OutboxMessageFactory $messageFactory
    ) {
    }

    public function write(EventRecords $records): void
    {
        $messages = [];

        foreach ($records as $record) {
            $messages[] = $this->messageFactory->messageOf(record: $record);
        }

        if ($messages === []) {
            return;
        }

        $statement = OutboxStatement::preparedOn(connection: $this->connection, tableLayout: $this->tableLayout);

        foreach ($messages as $message) {
            $statement->insert(message: $message);
        }
    }

    public function preservingMicroseconds(): OutboxWriter
    {
        return clone($this, ['messageFactory' => $this->messageFactory->preservingMicroseconds()]);
    }
}
