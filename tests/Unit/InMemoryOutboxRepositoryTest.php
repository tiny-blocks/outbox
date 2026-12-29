<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Unit;

use PHPUnit\Framework\TestCase;
use Test\TinyBlocks\Outbox\Models\EventRecordFactory;
use Test\TinyBlocks\Outbox\Models\OrderPlaced;
use TinyBlocks\BuildingBlocks\Event\EventRecords;
use TinyBlocks\Outbox\InMemoryOutboxRepository;

final class InMemoryOutboxRepositoryTest extends TestCase
{
    public function testRecordsWhenNothingWasPushedThenThereAreNone(): void
    {
        /** @Given a repository without records */
        $repository = InMemoryOutboxRepository::create();

        /** @When reading its records */
        $records = $repository->records();

        /** @Then there are none */
        self::assertTrue($records->isEmpty());
    }

    public function testRecordsWhenPushedTwiceThenTheyAreKeptInTheOrderReceived(): void
    {
        /** @Given a repository */
        $repository = InMemoryOutboxRepository::create();

        /** @And a first record */
        $first = EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order');

        /** @And a second record */
        $second = EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order');

        /** @And both were pushed together */
        $repository->push(records: EventRecords::createFrom(elements: [$first, $second]));

        /** @When pushing the first one again */
        $repository->push(records: EventRecords::createFrom(elements: [$first]));

        /** @Then the same records are kept, the repeated one included */
        self::assertSame([$first, $second, $first], iterator_to_array($repository->records()));
    }
}
