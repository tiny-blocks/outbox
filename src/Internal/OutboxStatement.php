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

    public static function preparedOn(int $rows, Connection $connection, TableLayout $tableLayout): OutboxStatement
    {
        $columns = $tableLayout->columns;
        $template = 'INSERT INTO %s (%s, %s, %s, %s, %s, %s, %s, %s) VALUES %s';
        $rowTemplate = '(?, ?, ?, ?, ?, ?, ?, %s)';
        $row = sprintf(
            $rowTemplate,
            OccurredAtExpression::acceptedBy(platform: $connection->getDatabasePlatform())->value
        );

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
                    implode(', ', array_pad([], $rows, $row))
                )
            ),
            uniqueConstraint: $tableLayout->uniqueConstraint
        );
    }

    public function insert(OutboxBatch $batch): void
    {
        try {
            $batch->insertThrough(statement: $this->statement);
        } catch (UniqueConstraintViolationException $violation) {
            throw $batch->conflictOver(violation: $violation, uniqueConstraint: $this->uniqueConstraint);
        }
    }
}
