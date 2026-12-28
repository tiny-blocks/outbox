<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Test\TinyBlocks\Outbox\Models\InventoryReserved;
use TinyBlocks\Outbox\Internal\EventSerializer;

final class EventSerializerTest extends TestCase
{
    public function testSerializeWhenSameEventTypeThenTheMapperIsReused(): void
    {
        /** @Given an event serializer */
        $events = EventSerializer::default();

        /** @And the mappers it keeps by event type */
        $mappers = new ReflectionProperty(EventSerializer::class, 'mappers');

        /** @And an event is already serialized */
        $events->serialize(event: new InventoryReserved(sku: 'SKU-1', quantity: 1));

        /** @And the mapper of its type is known */
        $mapper = $mappers->getValue($events)[InventoryReserved::class];

        /** @When another event of the same type is serialized */
        $events->serialize(event: new InventoryReserved(sku: 'SKU-2', quantity: 2));

        /** @Then the same mapper serves both */
        self::assertSame($mapper, $mappers->getValue($events)[InventoryReserved::class]);
    }

    public function testDefaultWhenAskedTwiceThenTheSameSerializerIsReturned(): void
    {
        /** @Given the default serializer */
        $events = EventSerializer::default();

        /** @When it is asked for again */
        $again = EventSerializer::default();

        /** @Then the same one is returned, with the mappers that it already has */
        self::assertSame($events, $again);
    }
}
