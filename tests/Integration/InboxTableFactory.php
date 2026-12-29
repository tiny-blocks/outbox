<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Integration;

use Doctrine\DBAL\Connection;
use TinyBlocks\Outbox\Schema\InboxTableLayout;

final readonly class InboxTableFactory
{
    private function __construct()
    {
    }

    public static function create(Connection $connection, string $eventIdType, InboxTableLayout $tableLayout): void
    {
        $template = <<<SQL
        CREATE TABLE IF NOT EXISTS %s
        (
            %s           %s           NOT NULL,
            %s           VARCHAR(64)  NOT NULL,
            %s           VARCHAR(255) NOT NULL,
            processed_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            PRIMARY KEY (%s, %s)
        ) ENGINE = InnoDB
          DEFAULT CHARSET = utf8mb4
        SQL;

        $connection->executeStatement(
            sprintf(
                $template,
                $tableLayout->tableName,
                $tableLayout->eventId->name(),
                $eventIdType,
                $tableLayout->producer,
                $tableLayout->eventType,
                $tableLayout->eventId->name(),
                $tableLayout->producer
            )
        );
    }
}
