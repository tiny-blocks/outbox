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
use TinyBlocks\Uuid\Version;

final readonly class OutboxMessage
{
    private const int PARAMETERS = 8;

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

    public function bytes(): int
    {
        return strlen($this->payload->toJson());
    }

    public function bindTo(int $row, Statement $statement): void
    {
        $position = ($row * self::PARAMETERS);
        $statement->bindValue(param: ($position + 1), value: $this->id->value, type: $this->id->type);
        $statement->bindValue(param: ($position + 2), value: $this->aggregateId->value, type: $this->aggregateId->type);
        $statement->bindValue(param: ($position + 3), value: $this->record->aggregateType);
        $statement->bindValue(param: ($position + 4), value: $this->record->eventType->value);
        $statement->bindValue(param: ($position + 5), value: $this->record->revision->value);
        $statement->bindValue(param: ($position + 6), value: $this->record->aggregateVersion->value);
        $statement->bindValue(param: ($position + 7), value: $this->payload->toJson());
        $statement->bindValue(param: ($position + 8), value: $this->record->occurredAt->toIso8601());
    }

    public function follows(OutboxMessage $previous): bool
    {
        return $this->record->aggregateType === $previous->record->aggregateType
            && $this->aggregateId->value === $previous->aggregateId->value
            && $this->id->sortsAfter(other: $previous->id)
            && $this->record->id->version() === Version::V7
            && $previous->record->id->version() === Version::V7;
    }

    public function conflictUpTo(
        OutboxMessage $last,
        UniqueConstraintViolationException $violation,
        UniqueConstraint $uniqueConstraint
    ): DuplicateAggregateVersion|DuplicateOutboxEvent {
        return $uniqueConstraint->isViolatedBy(exception: $violation)
            ? DuplicateAggregateVersion::forRecords(
                previous: $violation,
                aggregateId: $this->identity->value,
                aggregateType: $this->record->aggregateType,
                firstAggregateVersion: $this->record->aggregateVersion->value,
                lastAggregateVersion: $last->record->aggregateVersion->value
            )
            : DuplicateOutboxEvent::forRecords(
                previous: $violation,
                firstEventId: $this->record->id->toString(),
                lastEventId: $last->record->id->toString()
            );
    }
}
