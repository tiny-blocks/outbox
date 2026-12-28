<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Integration;

use TinyBlocks\BuildingBlocks\Event\IntegrationEventRecord;
use TinyBlocks\Outbox\Serialization\PayloadSerializer;
use TinyBlocks\Outbox\Serialization\SerializedPayload;

final readonly class PositionalSerializer implements PayloadSerializer
{
    public function supports(IntegrationEventRecord $integrationEventRecord): bool
    {
        return $integrationEventRecord->aggregateType === 'Order';
    }

    public function serialize(IntegrationEventRecord $integrationEventRecord): SerializedPayload
    {
        return SerializedPayload::fromArray(payload: ['type' => $integrationEventRecord->aggregateType]);
    }
}
