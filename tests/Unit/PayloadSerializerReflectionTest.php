<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Test\TinyBlocks\Outbox\Models\EventRecordFactory;
use Test\TinyBlocks\Outbox\Models\OrderPlaced;
use Test\TinyBlocks\Outbox\Models\PaymentConfirmed;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventRecord;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;

final class PayloadSerializerReflectionTest extends TestCase
{
    public function testSerializeWhenDateThenItIsWrittenInSeconds(): void
    {
        /** @Given an integration event whose only property is a date */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new PaymentConfirmed(
                confirmedAt: new DateTimeImmutable('2026-02-13T08:49:44.931408+00:00')
            )
        );

        /** @When the event is serialized */
        $payload = new PayloadSerializerReflection()->serialize(record: $record);

        /** @Then the date is written in seconds */
        self::assertSame('{"confirmedAt":"2026-02-13T08:49:44+00:00"}', $payload->toJson());
    }

    public function testSerializeWhenPreservingMicrosecondsThenTheDateKeepsThem(): void
    {
        /** @Given an integration event whose only property is a date */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new PaymentConfirmed(
                confirmedAt: new DateTimeImmutable('2026-02-13T08:49:44.931408+00:00')
            )
        );

        /** @When the event is serialized by a serializer that keeps the microseconds */
        $payload = new PayloadSerializerReflection()->preservingMicroseconds()->serialize(record: $record);

        /** @Then the date keeps its microseconds */
        self::assertSame('{"confirmedAt":"2026-02-13T08:49:44.931408+00:00"}', $payload->toJson());
    }
}
