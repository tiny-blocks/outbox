<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Statement;
use TinyBlocks\Outbox\Schema\TableLayout;
use TinyBlocks\Outbox\Schema\UniqueConstraint;

final readonly class OutboxStatement
{
    private function __construct(private Statement $statement, private UniqueConstraint $uniqueConstraint)
    {
    }

    public static function preparedOn(Connection $connection, TableLayout $tableLayout): OutboxStatement
    {
        $columns = $tableLayout->columns;
        $template = 'INSERT INTO %s (%s, %s, %s, %s, %s, %s, %s, %s) VALUES (?, ?, ?, ?, ?, ?, ?, %s)';

        return new OutboxStatement(
            statement: $connection->prepare(
                sql: sprintf(
                    $template,
                    $tableLayout->tableName,
                    $columns->id->name(),
                    $columns->aggregateId->name(),
                    $columns->aggregateType,
                    $columns->eventType,
                    $columns->revision,
                    $columns->aggregateVersion,
                    $columns->payload,
                    $columns->occurredAt,
                    OccurredAtExpression::acceptedBy(platform: $connection->getDatabasePlatform())->value
                )
            ),
            uniqueConstraint: $tableLayout->uniqueConstraint
        );
    }

    public function insert(OutboxMessage $message): void
    {
        try {
            $message->insertThrough(statement: $this->statement);
        } catch (UniqueConstraintViolationException $violation) {
            throw $message->conflictOver(violation: $violation, uniqueConstraint: $this->uniqueConstraint);
        }
    }
}
