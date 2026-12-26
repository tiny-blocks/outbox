<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Test\TinyBlocks\Outbox\Models\EventRecordFactory;
use Test\TinyBlocks\Outbox\Models\InventoryReserved;
use TinyBlocks\BuildingBlocks\Event\EventRecords;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslators;
use TinyBlocks\BuildingBlocks\Utc;
use TinyBlocks\Outbox\DoctrineOutboxRepository;
use TinyBlocks\Outbox\Exceptions\DuplicateAggregateVersion;
use TinyBlocks\Outbox\Schema\TableLayout;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;

final class MariaDatabaseTest extends TestCase
{
    private static Connection $connection;

    public static function setUpBeforeClass(): void
    {
        MariaDatabase::instance()->start();

        self::$connection = MariaDatabase::instance()->connection();
    }

    protected function setUp(): void
    {
        self::$connection->executeStatement('DROP TABLE IF EXISTS outbox_events');
        OutboxTableFactory::createWithBinaryIdentities(
            connection: self::$connection,
            tableLayout: TableLayout::default()
        );
    }

    protected function tearDown(): void
    {
        if (self::$connection->isTransactionActive()) {
            self::$connection->rollBack();
        }
    }

    public function testPushWhenAggregateVersionIsRepeatedThenDuplicateAggregateVersion(): void
    {
        /** @Given a repository on MariaDB */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And an aggregate identity */
        $aggregateId = '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e';

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And the first version of the aggregate is already in the outbox */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new InventoryReserved(sku: 'SKU-1', quantity: 1),
                aggregateId: $aggregateId,
                aggregateType: 'Inventory'
            )
        ]));

        /** @Then an exception indicating a duplicate aggregate version is thrown */
        $this->expectException(DuplicateAggregateVersion::class);

        /** @When pushing another event with the same aggregate version */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new InventoryReserved(sku: 'SKU-2', quantity: 2),
                aggregateId: $aggregateId,
                aggregateType: 'Inventory'
            )
        ]));
    }

    public function testPushWhenSessionIsNotInUtcThenTheInstantIsKeptWithItsMicroseconds(): void
    {
        /** @Given a repository on MariaDB */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And a session three hours behind UTC */
        self::$connection->executeStatement("SET time_zone = '-03:00'");

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an event that occurred at a known instant */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new InventoryReserved(sku: 'SKU-1', quantity: 1),
                occurredAt: Utc::fromIso8601(value: '2026-02-13T08:49:44.931408+00:00'),
                aggregateType: 'Inventory'
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then the column holds the same instant */
        self::assertSame(
            '1770972584.931408',
            self::$connection->fetchOne('SELECT UNIX_TIMESTAMP(occurred_at) FROM outbox_events')
        );
    }
}
