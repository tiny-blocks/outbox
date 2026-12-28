<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Statement;
use TinyBlocks\BuildingBlocks\Event\EventRecord;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventRecord;
use TinyBlocks\Outbox\Exceptions\DuplicateAggregateVersion;
use TinyBlocks\Outbox\Exceptions\DuplicateOutboxEvent;
use TinyBlocks\Outbox\Schema\Columns;
use TinyBlocks\Outbox\Schema\UniqueConstraint;
use TinyBlocks\Outbox\Serialization\SerializedPayload;

final readonly class OutboxMessage
{
    private function __construct(
        private IdentityBinding $id,
        private EventRecord|IntegrationEventRecord $record,
        private SerializedPayload $payload,
        private AggregateIdentity $identity,
        private IdentityBinding $aggregateId
    ) {
    }

    public static function from(
        EventRecord|IntegrationEventRecord $record,
        Columns $columns,
        SerializedPayload $payload
    ): OutboxMessage {
        $identity = AggregateIdentity::from(
            column: $columns->aggregateId,
            identity: $record->aggregateId,
            aggregateType: $record->aggregateType
        );

        return new OutboxMessage(
            id: IdentityBinding::of(value: $record->id->toString(), column: $columns->id),
            record: $record,
            payload: $payload,
            identity: $identity,
            aggregateId: IdentityBinding::of(value: $identity->value, column: $columns->aggregateId)
        );
    }

    public function conflictOver(
        UniqueConstraintViolationException $violation,
        UniqueConstraint $uniqueConstraint
    ): DuplicateAggregateVersion|DuplicateOutboxEvent {
        return $uniqueConstraint->isViolatedBy(exception: $violation)
            ? DuplicateAggregateVersion::forRecord(
                previous: $violation,
                aggregateId: $this->identity->value,
                aggregateType: $this->record->aggregateType,
                aggregateVersion: $this->record->aggregateVersion->value
            )
            : DuplicateOutboxEvent::forRecord(eventId: $this->record->id->toString(), previous: $violation);
    }

    public function insertThrough(Statement $statement): void
    {
        $statement->bindValue(param: 1, value: $this->id->value, type: $this->id->type);
        $statement->bindValue(param: 2, value: $this->aggregateId->value, type: $this->aggregateId->type);
        $statement->bindValue(param: 3, value: $this->record->aggregateType);
        $statement->bindValue(param: 4, value: $this->record->eventType->value);
        $statement->bindValue(param: 5, value: $this->record->revision->value);
        $statement->bindValue(param: 6, value: $this->record->aggregateVersion->value);
        $statement->bindValue(param: 7, value: $this->payload->toJson());
        $statement->bindValue(param: 8, value: $this->record->occurredAt->toIso8601());
        $statement->executeStatement();
    }
}
