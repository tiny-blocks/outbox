<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Doctrine\DBAL\Connection;
use TinyBlocks\BuildingBlocks\Event\EventRecord;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventRecord;
use TinyBlocks\Outbox\Schema\TableLayout;
use TinyBlocks\Outbox\Serialization\SerializedPayload;

final readonly class OutboxInsert
{
    private function __construct(
        private IdentityBinding $id,
        private EventRecord|IntegrationEventRecord $record,
        private SerializedPayload $payload,
        private IdentityBinding $aggregateId,
        private TableLayout $tableLayout
    ) {
    }

    public static function from(
        EventRecord|IntegrationEventRecord $record,
        SerializedPayload $payload,
        AggregateIdentity $aggregateId,
        TableLayout $tableLayout
    ): OutboxInsert {
        $columns = $tableLayout->columns;

        return new OutboxInsert(
            id: IdentityBinding::of(value: $record->id->toString(), column: $columns->id),
            record: $record,
            payload: $payload,
            aggregateId: IdentityBinding::of(value: $aggregateId->value, column: $columns->aggregateId),
            tableLayout: $tableLayout
        );
    }

    public function executeOn(Connection $connection): void
    {
        $template = <<<SQL
        INSERT INTO %s (%s, %s, %s, %s, %s, %s, %s, %s)
        VALUES (:id, :aggregateId, :aggregateType, :eventType, :revision,
                :aggregateVersion, :payload, %s)
        SQL;

        $columns = $this->tableLayout->columns;

        $connection->executeStatement(
            sql: sprintf(
                $template,
                $this->tableLayout->tableName,
                $columns->id->name(),
                $columns->aggregateId->name(),
                $columns->aggregateType,
                $columns->eventType,
                $columns->revision,
                $columns->aggregateVersion,
                $columns->payload,
                $columns->occurredAt,
                OccurredAtExpression::acceptedBy(platform: $connection->getDatabasePlatform())->value
            ),
            types: [
                'id'          => $this->id->type,
                'aggregateId' => $this->aggregateId->type
            ],
            params: [
                'id'               => $this->id->value,
                'aggregateId'      => $this->aggregateId->value,
                'aggregateType'    => $this->record->aggregateType,
                'eventType'        => $this->record->eventType->value,
                'revision'         => $this->record->revision->value,
                'aggregateVersion' => $this->record->aggregateVersion->value,
                'payload'          => $this->payload->toJson(),
                'occurredAt'       => $this->record->occurredAt->toIso8601()
            ]
        );
    }
}
