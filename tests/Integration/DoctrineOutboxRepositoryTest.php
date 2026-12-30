<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Integration;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Statement;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TinyBlocks\Outbox\Models\AppointmentId;
use Test\TinyBlocks\Outbox\Models\EventRecordFactory;
use Test\TinyBlocks\Outbox\Models\InventoryReserved;
use Test\TinyBlocks\Outbox\Models\InvoiceNumber;
use Test\TinyBlocks\Outbox\Models\Order;
use Test\TinyBlocks\Outbox\Models\OrderCanceled;
use Test\TinyBlocks\Outbox\Models\OrderPlaced;
use Test\TinyBlocks\Outbox\Models\OrderPlacedTranslator;
use Test\TinyBlocks\Outbox\Models\PaymentId;
use Test\TinyBlocks\Outbox\Models\PaymentReceived;
use Test\TinyBlocks\Outbox\Models\ProductReserved;
use Test\TinyBlocks\Outbox\Models\RefundIssued;
use Test\TinyBlocks\Outbox\Models\RefundIssuedTranslator;
use Test\TinyBlocks\Outbox\Models\ShipmentId;
use Test\TinyBlocks\Outbox\Models\TrackingCode;
use Test\TinyBlocks\Outbox\Unit\DriverExceptionStub;
use Test\TinyBlocks\Outbox\Unit\InvalidPayloadSerializer;
use Test\TinyBlocks\Outbox\Unit\OrderPlacedSerializer;
use TinyBlocks\BuildingBlocks\Aggregate\AggregateVersion;
use TinyBlocks\BuildingBlocks\Event\EventRecord;
use TinyBlocks\BuildingBlocks\Event\EventRecords;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslators;
use TinyBlocks\BuildingBlocks\Utc;
use TinyBlocks\Outbox\DoctrineOutboxRepository;
use TinyBlocks\Outbox\Exceptions\DuplicateAggregateVersion;
use TinyBlocks\Outbox\Exceptions\DuplicateOutboxEvent;
use TinyBlocks\Outbox\Exceptions\IdentityIsNotUuid;
use TinyBlocks\Outbox\Exceptions\InvalidPayloadJson;
use TinyBlocks\Outbox\Exceptions\OutboxRequiresActiveTransaction;
use TinyBlocks\Outbox\Exceptions\PayloadSerializerNotConfigured;
use TinyBlocks\Outbox\Exceptions\UnsupportedAggregateIdentity;
use TinyBlocks\Outbox\Schema\Columns;
use TinyBlocks\Outbox\Schema\IdentityColumnType;
use TinyBlocks\Outbox\Schema\TableLayout;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;
use TinyBlocks\Uuid\AnyUuid;
use TinyBlocks\Uuid\Exceptions\InvalidUuid;
use TinyBlocks\Uuid\UuidV4;

final class DoctrineOutboxRepositoryTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        self::$connection->executeStatement('DROP TABLE IF EXISTS outbox_events');
        OutboxTableFactory::createWithBinaryIdentities(
            connection: self::$connection,
            tableLayout: TableLayout::default()
        );
    }

    public function testPushWhenTwoRecordsThenBothPersisted(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing the records of two aggregates */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateType: 'Order'
            ),
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then exactly two records are stored */
        self::assertSame(2, (int)self::$connection->fetchOne('SELECT COUNT(*) FROM outbox_events'));
    }

    public function testPushWhenEventHasLaterRevisionThenItIsStored(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an event in its second revision */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(event: new OrderCanceled(), aggregateType: 'Order')
        ]));

        /** @Then the revision of the event is stored */
        self::assertSame(2, self::$connection->fetchOne('SELECT revision FROM outbox_events'));
    }

    public function testPushWhenIdentityIsNotUuidThenTheCauseIsKept(): void
    {
        /** @Given a repository whose aggregate id column is binary */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        try {
            /** @When pushing an event of an aggregate identified by a text */
            $repository->push(records: EventRecords::createFrom(elements: [
                EventRecordFactory::create(event: new OrderPlaced(), aggregateId: 'order-1', aggregateType: 'Order')
            ]));
        } catch (IdentityIsNotUuid $exception) {
            /** @Then the failure to read the UUID is the previous exception */
            self::assertInstanceOf(InvalidUuid::class, $exception->getPrevious());
        }
    }

    public function testPushWhenCallerRollsBackThenNoRecordPersisted(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the caller opens a transaction */
        self::$connection->beginTransaction();

        /** @And a record is pushed inside the caller transaction */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]));

        /** @When the caller rolls back the transaction */
        self::$connection->rollBack();

        /** @Then no records are persisted */
        self::assertSame(0, (int)self::$connection->fetchOne('SELECT COUNT(*) FROM outbox_events'));
    }

    public function testPushWhenKnownIdThenPersistedIdMatchesOriginal(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And a record with a known id */
        $recordId = UuidV4::generate();

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing the record */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                id: $recordId,
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then the persisted id bytes match the original record id */
        $row = self::$connection->fetchAssociative(
            'SELECT id FROM outbox_events WHERE id = UUID_TO_BIN(?)',
            [$recordId->toString()]
        );
        self::assertSame($recordId->toBytes(), $row['id']);
    }

    public function testPushWhenIdentityIsNotUuidThenIdentityIsNotUuid(): void
    {
        /** @Given a repository whose aggregate id column is binary */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @Then an exception that names the column and hides the identity is thrown */
        $this->expectException(IdentityIsNotUuid::class);
        $this->expectExceptionMessageMatches(
            '/\AColumn <aggregate_id> stores only UUIDs\. Use IdentityColumnType::STRING for any other identity\.\z/'
        );

        /** @When pushing an event of an aggregate identified by a text */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(event: new OrderPlaced(), aggregateId: 'order-1', aggregateType: 'Order')
        ]));
    }

    public function testPushWhenIdentityWrapsUuidThenItsBytesAreStored(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And an aggregate identity that wraps a Uuid */
        $aggregateId = new PaymentId(value: AnyUuid::fromString(value: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e'));

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an event of that aggregate */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecord::from(
                event: new OrderPlaced(),
                aggregateId: $aggregateId,
                aggregateType: 'Payment',
                aggregateVersion: AggregateVersion::first()
            )
        ]));

        /** @Then the bytes of the identity are stored */
        self::assertSame(
            '018F8E941C2A7C3D9B4E5F6A7B8C9D0E',
            self::$connection->fetchOne('SELECT HEX(aggregate_id) FROM outbox_events')
        );
    }

    public function testPushWhenStringIdentitiesThenTheyAreBoundAsText(): void
    {
        /** @Given a connection */
        $connection = self::createStub(Connection::class);

        /** @And the connection has an active transaction */
        $connection->method('isTransactionActive')->willReturn(true);

        /** @And a table layout with string identity columns */
        $tableLayout = TableLayout::builder()
            ->withColumns(
                columns: Columns::builder()
                    ->withId(name: 'id', type: IdentityColumnType::STRING)
                    ->withAggregateId(name: 'aggregate_id', type: IdentityColumnType::STRING)
                    ->build()
            )
            ->build();

        /** @And a prepared statement */
        $statement = self::createStub(Statement::class);

        /** @And the connection prepares it */
        $connection->method('prepare')->willReturn($statement);

        /** @And the types of the bound values, by position */
        $types = [];

        /** @And the statement keeps each type that it receives */
        $statement->method('bindValue')->willReturnCallback(
            function (int $position, mixed $value, ParameterType $type = ParameterType::STRING) use (&$types): void {
                $types[$position] = $type;
            }
        );

        /** @When pushing a record with that layout */
        new DoctrineOutboxRepository(
            connection: $connection,
            serializers: PayloadSerializers::createFromEmpty(),
            tableLayout: $tableLayout,
            translators: IntegrationEventTranslators::createFromEmpty()
        )->push(
            records: EventRecords::createFrom(elements: [
                EventRecordFactory::create(
                    event: new OrderPlaced(),
                    aggregateType: 'Order'
                )
            ])
        );

        /** @Then both identities are bound as text */
        self::assertSame([ParameterType::STRING, ParameterType::STRING], [$types[1], $types[2]]);
    }

    public function testPushWhenIdentityIsStringableThenItsTextIsStored(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And an aggregate identity that wraps a Stringable */
        $aggregateId = new ShipmentId(value: new TrackingCode(code: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e'));

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an event of that aggregate */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecord::from(
                event: new OrderPlaced(),
                aggregateId: $aggregateId,
                aggregateType: 'Shipment',
                aggregateVersion: AggregateVersion::first()
            )
        ]));

        /** @Then the bytes of the identity are stored */
        self::assertSame(
            '018F8E941C2A7C3D9B4E5F6A7B8C9D0E',
            self::$connection->fetchOne('SELECT HEX(aggregate_id) FROM outbox_events')
        );
    }

    public function testPushWhenDuplicateEventIdThenDuplicateOutboxEvent(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And a record with a fixed id */
        $records = EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]);

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And the record is pushed once */
        $repository->push(records: $records);

        /** @Then an exception indicating a duplicate event is thrown */
        $this->expectException(DuplicateOutboxEvent::class);

        /** @When pushing the same record again */
        $repository->push(records: $records);
    }

    public function testPushWhenEventRecordsIsEmptyThenNothingIsPrepared(): void
    {
        /** @Given a connection */
        $connection = $this->createMock(Connection::class);

        /** @And the connection has an active transaction */
        $connection->method('isTransactionActive')->willReturn(true);

        /** @Then the connection prepares no statement */
        $connection->expects(self::never())->method('prepare');

        /** @When pushing no records */
        new DoctrineOutboxRepository(
            connection: $connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        )->push(records: EventRecords::createFromEmpty());
    }

    public function testPushWhenIdentityIsAnIntegerThenTheNumberIsStored(): void
    {
        /** @Given a layout with a STRING aggregate id column */
        $tableLayout = TableLayout::builder()
            ->withTableName(tableName: 'invoice_outbox')
            ->withColumns(
                columns: Columns::builder()
                    ->withId(name: 'id', type: IdentityColumnType::STRING)
                    ->withAggregateId(name: 'aggregate_id', type: IdentityColumnType::STRING)
                    ->build()
            )
            ->build();

        /** @And the outbox table is registered for cleanup */
        self::registerTableForCleanup(tableName: 'invoice_outbox');

        /** @And the outbox table is created */
        OutboxTableFactory::createWithStringIdentities(
            connection: self::$connection,
            tableLayout: $tableLayout
        );

        /** @And a repository using that layout */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            tableLayout: $tableLayout,
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an event of an aggregate identified by a number */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecord::from(
                event: new OrderPlaced(),
                aggregateId: new InvoiceNumber(value: 42),
                aggregateType: 'Invoice',
                aggregateVersion: AggregateVersion::first()
            )
        ]));

        /** @Then the number is stored as text */
        self::assertSame('42', self::$connection->fetchOne('SELECT aggregate_id FROM invoice_outbox'));
    }

    public function testPushWhenEventRecordsIsEmptyThenNoInsertIsExecuted(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an empty EventRecords collection */
        $repository->push(records: EventRecords::createFromEmpty());

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then no records are persisted */
        self::assertSame(0, (int)self::$connection->fetchOne('SELECT COUNT(*) FROM outbox_events'));
    }

    public function testPushWhenTranslatorRenamesItsParameterThenItIsUsed(): void
    {
        /** @Given a repository whose translator gives its parameter another name */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new PayloadSerializerReflection()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new PositionalTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an event that the translator supports */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order')
        ]));

        /** @Then the integration event is stored */
        self::assertSame('OrderShipped', self::$connection->fetchOne('SELECT event_type FROM outbox_events'));
    }

    public function testPushWhenNullTableLayoutThenSqlUsesDefaultTableName(): void
    {
        /** @Given a connection */
        $connection = $this->createMock(Connection::class);

        /** @And the connection has an active transaction */
        $connection->method('isTransactionActive')->willReturn(true);

        /** @Then the SQL statement targets the default table name */
        $connection->expects(self::once())
            ->method('prepare')
            ->with(self::stringContains('outbox_events'));

        /** @When pushing a record using the default table layout */
        new DoctrineOutboxRepository(
            connection: $connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        )->push(
            records: EventRecords::createFrom(elements: [
                EventRecordFactory::create(
                    event: new OrderPlaced(),
                    aggregateType: 'Order'
                )
            ])
        );
    }

    public function testPushWhenSerializerRenamesItsParametersThenItIsUsed(): void
    {
        /** @Given a repository whose serializer gives its parameters another name */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new PositionalSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an event that becomes an integration event */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order')
        ]));

        /** @Then the payload is the one of the serializer */
        self::assertSame('{"type": "Order"}', self::$connection->fetchOne('SELECT payload FROM outbox_events'));
    }

    public function testPushWhenStringIdentityTypeStoredThenIdIsUuidString(): void
    {
        /** @Given a layout with STRING identity columns */
        $tableLayout = TableLayout::builder()
            ->withTableName(tableName: 'string_outbox')
            ->withColumns(
                columns: Columns::builder()
                    ->withId(name: 'id', type: IdentityColumnType::STRING)
                    ->withAggregateId(name: 'aggregate_id', type: IdentityColumnType::STRING)
                    ->build()
            )
            ->build();

        /** @And any pre-existing string outbox table is dropped */
        self::$connection->executeStatement('DROP TABLE IF EXISTS string_outbox');

        /** @And the string outbox table is registered for cleanup */
        self::registerTableForCleanup(tableName: 'string_outbox');

        /** @And the string outbox table is created */
        OutboxTableFactory::createWithStringIdentities(
            connection: self::$connection,
            tableLayout: $tableLayout
        );

        /** @And a repository using the string layout */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            tableLayout: $tableLayout,
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing a record */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then the id is stored as a 36-character UUID string */
        $row = self::$connection->fetchAssociative('SELECT id FROM string_outbox LIMIT 1');
        self::assertSame(36, strlen($row['id']));
    }

    public function testPushWhenCustomTableLayoutThenSqlUsesCustomTableName(): void
    {
        /** @Given a connection */
        $connection = $this->createMock(Connection::class);

        /** @And the connection has an active transaction */
        $connection->method('isTransactionActive')->willReturn(true);

        /** @And a custom table layout with a distinct table name */
        $tableLayout = TableLayout::builder()->withTableName(tableName: 'custom_outbox')->build();

        /** @Then the SQL statement targets the custom table name */
        $connection->expects(self::once())
            ->method('prepare')
            ->with(self::stringContains('custom_outbox'));

        /** @When pushing a record using the custom table layout */
        new DoctrineOutboxRepository(
            connection: $connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            tableLayout: $tableLayout,
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        )->push(
            records: EventRecords::createFrom(elements: [
                EventRecordFactory::create(
                    event: new OrderPlaced(),
                    aggregateType: 'Order'
                )
            ])
        );
    }

    public function testPushWhenDefaultLayoutThenIdentitiesAreBoundAsBinary(): void
    {
        /** @Given a connection */
        $connection = self::createStub(Connection::class);

        /** @And the connection has an active transaction */
        $connection->method('isTransactionActive')->willReturn(true);

        /** @And a prepared statement */
        $statement = self::createStub(Statement::class);

        /** @And the connection prepares it */
        $connection->method('prepare')->willReturn($statement);

        /** @And the types of the bound values, by position */
        $types = [];

        /** @And the statement keeps each type that it receives */
        $statement->method('bindValue')->willReturnCallback(
            function (int $position, mixed $value, ParameterType $type = ParameterType::STRING) use (&$types): void {
                $types[$position] = $type;
            }
        );

        /** @When pushing a record with the default table layout */
        new DoctrineOutboxRepository(
            connection: $connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        )->push(
            records: EventRecords::createFrom(elements: [
                EventRecordFactory::create(
                    event: new OrderPlaced(),
                    aggregateType: 'Order'
                )
            ])
        );

        /** @Then both identities are bound as binary */
        self::assertSame([ParameterType::BINARY, ParameterType::BINARY], [$types[1], $types[2]]);
    }

    public function testPushWhenEventIdAlreadyExistsThenTheExceptionNamesIt(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And an event is already in the outbox */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                id: AnyUuid::fromString(value: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e'),
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]));

        /** @Then an exception that names the repeated id is thrown */
        $this->expectException(DuplicateOutboxEvent::class);
        $this->expectExceptionMessage('Event with id <018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e> already exists in outbox.');

        /** @When pushing a new event followed by one with the repeated id */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            EventRecordFactory::create(
                id: AnyUuid::fromString(value: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e'),
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]));
    }

    public function testPushWhenIdentityWrapsUuidThenTheExceptionHasItsText(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And an event of an aggregate whose identity wraps a Uuid */
        $records = EventRecords::createFrom(elements: [
            EventRecord::from(
                event: new OrderPlaced(),
                aggregateId: new PaymentId(value: AnyUuid::fromString(value: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e')),
                aggregateType: 'Payment',
                aggregateVersion: AggregateVersion::first()
            )
        ]);

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And a repeated version of that aggregate */
        $repeated = EventRecords::createFrom(elements: [
            EventRecord::from(
                event: new OrderPlaced(),
                aggregateId: new PaymentId(value: AnyUuid::fromString(value: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e')),
                aggregateType: 'Payment',
                aggregateVersion: AggregateVersion::first()
            )
        ]);

        try {
            /** @When pushing both */
            $repository->push(records: $records);
            $repository->push(records: $repeated);
        } catch (DuplicateAggregateVersion $exception) {
            /** @Then the exception has the text of the identity */
            self::assertSame('018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e', $exception->aggregateId);
        }
    }

    public function testPushWhenSingleRecordThenAllFieldsPersistedCorrectly(): void
    {
        /** @Given a repository with a translator and an order placed serializer */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing the record */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                occurredAt: Utc::fromIso8601(value: '2024-06-01T12:00:00.654321+00:00'),
                aggregateType: 'Order',
                aggregateVersion: AggregateVersion::of(value: 3)
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then the row is retrievable from the database */
        $row = self::$connection->fetchAssociative('SELECT * FROM outbox_events LIMIT 1');

        /** @And the id is stored as 16-byte binary */
        self::assertSame(16, strlen($row['id']));

        /** @And the aggregate_id is stored as 16-byte binary */
        self::assertSame(16, strlen($row['aggregate_id']));

        /** @And the event_type reflects the integration event class */
        self::assertSame('OrderShipped', $row['event_type']);

        /** @And the revision is correct */
        self::assertSame(1, (int)$row['revision']);

        /** @And the aggregate_version is correct */
        self::assertSame(3, (int)$row['aggregate_version']);

        /** @And the payload matches the serializer output */
        self::assertSame('{}', $row['payload']);

        /** @And the aggregate_type is correct */
        self::assertSame('Order', $row['aggregate_type']);

        /** @And the occurred_at is stored with its microseconds */
        self::assertSame('2024-06-01 12:00:00.654321', $row['occurred_at']);
    }

    public function testPushWhenUntranslatedEventHasUuidThenItsTextIsStored(): void
    {
        /** @Given a repository without translators */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the identity of a product */
        $productId = AnyUuid::fromString(value: '0190b9a4-7a2c-7000-8000-000000000001');

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an event with that identity */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new ProductReserved(quantity: 2, productId: $productId),
                aggregateType: 'Product'
            )
        ]));

        /** @Then the payload has its text */
        self::assertEquals(
            ['quantity' => 2, 'productId' => '0190b9a4-7a2c-7000-8000-000000000001'],
            json_decode(self::$connection->fetchOne('SELECT payload FROM outbox_events'), true)
        );
    }

    public function testPushWhenCustomTableNameThenRecordStoredInCustomTable(): void
    {
        /** @Given a custom table layout with a different table name */
        $tableLayout = TableLayout::builder()
            ->withTableName(tableName: 'custom_outbox')
            ->build();

        /** @And any pre-existing custom table is dropped */
        self::$connection->executeStatement('DROP TABLE IF EXISTS custom_outbox');

        /** @And the custom table is registered for cleanup */
        self::registerTableForCleanup(tableName: 'custom_outbox');

        /** @And the custom table is created */
        OutboxTableFactory::createWithBinaryIdentities(
            connection: self::$connection,
            tableLayout: $tableLayout
        );

        /** @And a repository using the custom layout */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            tableLayout: $tableLayout,
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing a record */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then the record is in the custom table */
        self::assertSame(1, (int)self::$connection->fetchOne('SELECT COUNT(*) FROM custom_outbox'));

        /** @And the default table remains empty */
        self::assertSame(0, (int)self::$connection->fetchOne('SELECT COUNT(*) FROM outbox_events'));
    }

    public function testPushWhenThirdPayloadIsNotEncodableThenNoRowIsWritten(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        try {
            /** @When pushing three events, the last with text that JSON cannot hold */
            $repository->push(records: EventRecords::createFrom(elements: [
                EventRecordFactory::create(
                    event: new InventoryReserved(sku: 'SKU-1', quantity: 1),
                    aggregateType: 'Inventory'
                ),
                EventRecordFactory::create(
                    event: new InventoryReserved(sku: 'SKU-2', quantity: 1),
                    aggregateType: 'Inventory'
                ),
                EventRecordFactory::create(
                    event: new InventoryReserved(sku: "\xB1\x31", quantity: 1),
                    aggregateType: 'Inventory'
                )
            ]));
        } catch (InvalidPayloadJson) {
            /** @Then the open transaction has none of them */
            self::assertSame(0, self::$connection->fetchOne('SELECT COUNT(*) FROM outbox_events'));
        }
    }

    public function testPushWhenUuidWithNullBytesThenBytesPreservedInStorage(): void
    {
        /** @Given a UUID whose bytes include a leading null byte */
        $recordId = AnyUuid::fromBytes(value: "\x00\x11\x22\x33\x44\x55\x67\x77\x88\x99\xaa\xbb\xcc\xdd\xee\xff");

        /** @And a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing a record with the null-byte UUID */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                id: $recordId,
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then the retrieved bytes are identical to the original UUID bytes */
        $row = self::$connection->fetchAssociative('SELECT id FROM outbox_events LIMIT 1');
        self::assertSame($recordId->toBytes(), $row['id']);
    }

    public function testPushWhenIdentityColumnRenamesItsParameterThenItIsUsed(): void
    {
        /** @Given a layout whose aggregate id column gives its parameter another name */
        $tableLayout = TableLayout::builder()
            ->withTableName(tableName: 'invoice_outbox')
            ->withColumns(
                columns: Columns::from(
                    id: IdentityColumnType::STRING->toColumn(name: 'id'),
                    payload: 'payload',
                    revision: 'revision',
                    createdAt: 'created_at',
                    eventType: 'event_type',
                    occurredAt: 'occurred_at',
                    aggregateId: new PositionalIdentityColumn(name: 'aggregate_id'),
                    aggregateType: 'aggregate_type',
                    aggregateVersion: 'aggregate_version'
                )
            )
            ->build();

        /** @And the outbox table is registered for cleanup */
        self::registerTableForCleanup(tableName: 'invoice_outbox');

        /** @And the outbox table is created */
        OutboxTableFactory::createWithStringIdentities(
            connection: self::$connection,
            tableLayout: $tableLayout
        );

        /** @And a repository using that layout */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            tableLayout: $tableLayout,
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an event of an aggregate identified by a number */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecord::from(
                event: new OrderPlaced(),
                aggregateId: new InvoiceNumber(value: 42),
                aggregateType: 'Invoice',
                aggregateVersion: AggregateVersion::first()
            )
        ]));

        /** @Then the column stores the text that it made from the number */
        self::assertSame('INV-00042', self::$connection->fetchOne('SELECT aggregate_id FROM invoice_outbox'));
    }

    public function testPushWhenLazyRecordsRepeatTheirKeysThenAllArePersisted(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And lazy records that come from two sources with the same keys */
        $records = EventRecords::createLazyFromClosure(factory: static function (): Generator {
            yield from [EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order')];
            yield from [EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order')];
        });

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing them */
        $repository->push(records: $records);

        /** @Then the events of both sources are stored */
        self::assertSame(2, self::$connection->fetchOne('SELECT COUNT(*) FROM outbox_events'));
    }

    public function testPushWhenCompoundIdentityThenUnsupportedAggregateIdentity(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And an event of an aggregate identified by more than one field */
        $records = EventRecords::createFrom(elements: [
            EventRecord::from(
                event: new OrderPlaced(),
                aggregateId: new AppointmentId(tenantId: 'tenant-1', practitionerId: 'practitioner-7'),
                aggregateType: 'Appointment',
                aggregateVersion: AggregateVersion::first()
            )
        ]);

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @Then an exception that names the aggregate type is thrown */
        $this->expectException(UnsupportedAggregateIdentity::class);
        $this->expectExceptionMessage(
            'Identity of aggregate <Appointment> must have a scalar, Stringable or Uuid value, got <array>.'
        );

        /** @When pushing the event */
        $repository->push(records: $records);
    }

    public function testPushWhenNoTransactionThenOutboxRequiresActiveTransaction(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And a record to push */
        $records = EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]);

        /** @Then an exception requiring an active transaction is thrown */
        $this->expectException(OutboxRequiresActiveTransaction::class);
        $this->expectExceptionMessage('push() must be called within an active transaction.');

        /** @When pushing without an active transaction */
        $repository->push(records: $records);
    }

    public function testPushWhenNoTranslatorMatchesThenDomainEventRowIsPersisted(): void
    {
        /** @Given a repository with no translators and no serializers */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an inventory reserved record */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new InventoryReserved(sku: 'SKU-1', quantity: 3),
                aggregateType: 'Inventory'
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then the row is retrievable from the database */
        $row = self::$connection->fetchAssociative('SELECT * FROM outbox_events LIMIT 1');

        /** @And the event_type reflects the domain event type */
        self::assertSame('InventoryReserved', $row['event_type']);

        /** @And the revision comes from the domain event */
        self::assertSame(1, (int)$row['revision']);

        /** @And the payload reflects the domain event's public properties */
        self::assertSame(['sku' => 'SKU-1', 'quantity' => 3], json_decode($row['payload'], true));

        /** @And the aggregate_type is correct */
        self::assertSame('Inventory', $row['aggregate_type']);
    }

    public function testPushWhenUntranslatedEventHasDateThenItIsWrittenInSeconds(): void
    {
        /** @Given a repository without translators */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an event whose only property is a date */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new PaymentReceived(receivedAt: new DateTimeImmutable('2026-02-13T08:49:44.931408+00:00')),
                aggregateType: 'Payment'
            )
        ]));

        /** @Then the payload is an object that holds the date in seconds */
        self::assertSame(
            '{"receivedAt": "2026-02-13T08:49:44+00:00"}',
            self::$connection->fetchOne('SELECT payload FROM outbox_events')
        );
    }

    public function testPushWhenMultipleSerializersAndFirstMatchesThenFirstIsUsed(): void
    {
        /** @Given a repository with a translator and two serializers supporting the same integration event */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [
                new OrderPlacedSerializer(),
                new FallbackOrderPlacedSerializer()
            ]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an order placed event */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then the payload is from the first serializer, not the fallback */
        self::assertSame('{}', self::$connection->fetchOne('SELECT payload FROM outbox_events LIMIT 1'));
    }

    public function testPushWhenRecordHasAllFieldsThenTheStatementReceivesThemAll(): void
    {
        /** @Given a connection */
        $connection = self::createStub(Connection::class);

        /** @And the connection has an active transaction */
        $connection->method('isTransactionActive')->willReturn(true);

        /** @And a table layout with string identity columns */
        $tableLayout = TableLayout::builder()
            ->withColumns(
                columns: Columns::builder()
                    ->withId(name: 'id', type: IdentityColumnType::STRING)
                    ->withAggregateId(name: 'aggregate_id', type: IdentityColumnType::STRING)
                    ->build()
            )
            ->build();

        /** @And a prepared statement */
        $statement = $this->createMock(Statement::class);

        /** @And the connection prepares it */
        $connection->method('prepare')->willReturn($statement);

        /** @And the bound values, by position */
        $values = [];

        /** @And the statement keeps each value that it receives */
        $statement->method('bindValue')->willReturnCallback(
            function (int $position, mixed $value) use (&$values): void {
                $values[$position] = $value;
            }
        );

        /** @And the statement is executed once */
        $statement->expects(self::once())->method('executeStatement');

        /** @When pushing a record with all deterministic fields */
        new DoctrineOutboxRepository(
            connection: $connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            tableLayout: $tableLayout,
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        )->push(
            records: EventRecords::createFrom(elements: [
                EventRecordFactory::create(
                    id: AnyUuid::fromString(value: '550e8400-e29b-41d4-a716-446655440000'),
                    event: new OrderPlaced(),
                    occurredAt: Utc::fromIso8601(value: '2021-01-01T00:00:00.123456+00:00'),
                    aggregateId: '6ba7b810-9dad-11d1-80b4-00c04fd430c8',
                    aggregateType: 'Order'
                )
            ])
        );

        /** @Then the statement receives every value in the order of its columns */
        self::assertSame(
            [
                1 => '550e8400-e29b-41d4-a716-446655440000',
                2 => '6ba7b810-9dad-11d1-80b4-00c04fd430c8',
                3 => 'Order',
                4 => 'OrderShipped',
                5 => 1,
                6 => 1,
                7 => '{}',
                8 => '2021-01-01T00:00:00.123456+00:00'
            ],
            $values
        );
    }

    public function testPushWhenVersionAlreadyExistsThenTheExceptionNamesTheRange(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And the seventh version of an aggregate is already in the outbox */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateId: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e',
                aggregateType: 'Order',
                aggregateVersion: AggregateVersion::of(value: 7)
            )
        ]));

        /** @Then an exception that names both versions is thrown */
        $this->expectException(DuplicateAggregateVersion::class);
        $this->expectExceptionMessage(
            sprintf(
                'Duplicate aggregate version for <Order/%s> between aggregate versions <6> and <7>.',
                '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e'
            )
        );

        /** @When pushing the sixth version followed by the seventh again */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateId: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e',
                aggregateType: 'Order',
                aggregateVersion: AggregateVersion::of(value: 6)
            ),
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateId: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e',
                aggregateType: 'Order',
                aggregateVersion: AggregateVersion::of(value: 7)
            )
        ]));
    }

    public function testPushWhenAnAggregateHasSeveralEventsThenOneInsertWritesThem(): void
    {
        /** @Given a connection */
        $connection = $this->createMock(Connection::class);

        /** @And the connection has an active transaction */
        $connection->method('isTransactionActive')->willReturn(true);

        /** @And a prepared statement */
        $statement = $this->createMock(Statement::class);

        /** @And the bound values, by position */
        $values = [];

        /** @And the statement keeps each value that it receives */
        $statement->method('bindValue')->willReturnCallback(
            function (int $position, mixed $value) use (&$values): void {
                $values[$position] = $value;
            }
        );

        /** @Then the connection prepares one insert with two rows */
        $connection->expects(self::once())
            ->method('prepare')
            ->with(sprintf(
                'INSERT INTO outbox_events (%s, %s) VALUES %s, %s',
                'id, aggregate_id, aggregate_type, event_type, revision',
                'aggregate_version, payload, occurred_at',
                '(?, ?, ?, ?, ?, ?, ?, ?)',
                '(?, ?, ?, ?, ?, ?, ?, ?)'
            ))
            ->willReturn($statement);

        /** @And it is executed once */
        $statement->expects(self::once())->method('executeStatement');

        /** @When pushing two events of one aggregate */
        new DoctrineOutboxRepository(
            connection: $connection,
            serializers: PayloadSerializers::createFromEmpty(),
            tableLayout: TableLayout::builder()
                ->withColumns(
                    columns: Columns::builder()
                        ->withId(name: 'id', type: IdentityColumnType::STRING)
                        ->withAggregateId(name: 'aggregate_id', type: IdentityColumnType::STRING)
                        ->build()
                )
                ->build(),
            translators: IntegrationEventTranslators::createFromEmpty()
        )->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                id: AnyUuid::fromString(value: '018f8e94-1c2a-7000-8000-000000000001'),
                event: new OrderPlaced(),
                occurredAt: Utc::fromIso8601(value: '2021-01-01T00:00:00.000001+00:00'),
                aggregateId: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e',
                aggregateType: 'Order'
            ),
            EventRecordFactory::create(
                id: AnyUuid::fromString(value: '018f8e94-1c2a-7000-8000-000000000002'),
                event: new OrderPlaced(),
                occurredAt: Utc::fromIso8601(value: '2021-01-01T00:00:00.000002+00:00'),
                aggregateId: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e',
                aggregateType: 'Order',
                aggregateVersion: AggregateVersion::of(value: 2)
            )
        ]));

        /** @And the statement receives the values of the first row and then the ones of the second */
        self::assertSame(
            [
                1  => '018f8e94-1c2a-7000-8000-000000000001',
                2  => '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e',
                3  => 'Order',
                4  => 'OrderPlaced',
                5  => 1,
                6  => 1,
                7  => '{}',
                8  => '2021-01-01T00:00:00.000001+00:00',
                9  => '018f8e94-1c2a-7000-8000-000000000002',
                10 => '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e',
                11 => 'Order',
                12 => 'OrderPlaced',
                13 => 1,
                14 => 2,
                15 => '{}',
                16 => '2021-01-01T00:00:00.000002+00:00'
            ],
            $values
        );
    }

    public function testPushWhenOnlyOrderTranslatorRegisteredThenBothRowsPersisted(): void
    {
        /** @Given a repository with only an order translator and both serializers */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [
                new OrderPlacedSerializer(),
                new RefundIssuedSerializer()
            ]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing one order placed and one refund issued record */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateType: 'Order',
                aggregateVersion: AggregateVersion::of(value: 1)
            ),
            EventRecordFactory::create(
                event: new RefundIssued(),
                aggregateType: 'Refund',
                aggregateVersion: AggregateVersion::of(value: 1)
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then exactly two rows are persisted */
        self::assertSame(2, (int)self::$connection->fetchOne('SELECT COUNT(*) FROM outbox_events'));

        /** @And the translated row carries the integration event type */
        self::assertSame(
            'OrderShipped',
            self::$connection->fetchOne("SELECT event_type FROM outbox_events WHERE aggregate_type = 'Order'")
        );

        /** @And the untranslated row carries the domain event type */
        self::assertSame(
            'RefundIssued',
            self::$connection->fetchOne("SELECT event_type FROM outbox_events WHERE aggregate_type = 'Refund'")
        );
    }

    public function testPushWhenSerializerReturnsInvalidJsonThenInvalidPayloadJson(): void
    {
        /** @Given a repository with a translator and a serializer that produces invalid JSON */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new InvalidPayloadSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And a record to push */
        $records = EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]);

        /** @Then an exception indicating invalid JSON payload is thrown */
        $this->expectException(InvalidPayloadJson::class);
        $this->expectExceptionMessage('Payload of <8> bytes is not valid JSON: Syntax error.');

        /** @When pushing the record */
        $repository->push(records: $records);
    }

    public function testPushWhenConstraintNameIsCustomThenDuplicateAggregateVersion(): void
    {
        /** @Given a custom table layout with a distinct unique constraint name */
        $tableLayout = TableLayout::builder()
            ->withTableName(tableName: 'custom_constraint_outbox')
            ->withUniqueConstraint(name: 'unq_custom_outbox_aggregate_version')
            ->build();

        /** @And any pre-existing table is dropped */
        self::$connection->executeStatement('DROP TABLE IF EXISTS custom_constraint_outbox');

        /** @And the table is registered for cleanup */
        self::registerTableForCleanup(tableName: 'custom_constraint_outbox');

        /** @And the table is created with the custom constraint name */
        OutboxTableFactory::createWithBinaryIdentities(
            connection: self::$connection,
            tableLayout: $tableLayout
        );

        /** @And a repository using the custom table layout */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            tableLayout: $tableLayout,
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And a fixed aggregate identity */
        $aggregateId = UuidV4::generate()->toString();

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And a first record is pushed with that aggregate and aggregate version */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateId: $aggregateId,
                aggregateType: 'Order',
                aggregateVersion: AggregateVersion::of(value: 1)
            )
        ]));

        /** @Then an exception indicating a duplicate aggregate version is thrown */
        $this->expectException(DuplicateAggregateVersion::class);

        /** @When pushing a second record with the same aggregate and aggregate version */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateId: $aggregateId,
                aggregateType: 'Order',
                aggregateVersion: AggregateVersion::of(value: 1)
            )
        ]));
    }

    public function testPushWhenTranslatorViolatesAConstraintThenTheViolationIsKept(): void
    {
        /** @Given a repository whose translator breaks a unique constraint of another table */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFrom(elements: [new ConflictingTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @Then the violation is not reported as one of the outbox */
        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('shipments.PRIMARY');

        /** @When pushing an event that the translator supports */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order')
        ]));
    }

    public function testPushWhenPreservingMicrosecondsThenUntranslatedEventKeepsThem(): void
    {
        /** @Given a repository that keeps the microseconds of the dates in the payload */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        )->preservingMicroseconds();

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an event whose only property is a date */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new PaymentReceived(receivedAt: new DateTimeImmutable('2026-02-13T08:49:44.931408+00:00')),
                aggregateType: 'Payment'
            )
        ]));

        /** @Then the payload is an object that holds the date with its microseconds */
        self::assertSame(
            '{"receivedAt": "2026-02-13T08:49:44.931408+00:00"}',
            self::$connection->fetchOne('SELECT payload FROM outbox_events')
        );
    }

    public function testPushWhenThereAreSeveralAggregatesThenTheInsertIsPreparedOnce(): void
    {
        /** @Given a connection */
        $connection = $this->createMock(Connection::class);

        /** @And the connection has an active transaction */
        $connection->method('isTransactionActive')->willReturn(true);

        /** @And a prepared statement */
        $statement = $this->createMock(Statement::class);

        /** @Then the connection prepares it once */
        $connection->expects(self::once())->method('prepare')->willReturn($statement);

        /** @And it is executed for each record */
        $statement->expects(self::exactly(2))->method('executeStatement');

        /** @When pushing the records of two aggregates */
        new DoctrineOutboxRepository(
            connection: $connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        )->push(
            records: EventRecords::createFrom(elements: [
                EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
                EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order')
            ])
        );
    }

    public function testPushWhenCustomIdentityColumnThenItReceivesTheCompoundIdentity(): void
    {
        /** @Given a layout whose aggregate id column writes any identity as JSON */
        $tableLayout = TableLayout::builder()
            ->withTableName(tableName: 'appointment_outbox')
            ->withColumns(
                columns: Columns::from(
                    id: IdentityColumnType::STRING->toColumn(name: 'id'),
                    payload: 'payload',
                    revision: 'revision',
                    createdAt: 'created_at',
                    eventType: 'event_type',
                    occurredAt: 'occurred_at',
                    aggregateId: new JsonIdentityColumn(name: 'aggregate_id'),
                    aggregateType: 'aggregate_type',
                    aggregateVersion: 'aggregate_version'
                )
            )
            ->build();

        /** @And the outbox table is registered for cleanup */
        self::registerTableForCleanup(tableName: 'appointment_outbox');

        /** @And the outbox table is created */
        OutboxTableFactory::createWithStringIdentities(
            connection: self::$connection,
            tableLayout: $tableLayout
        );

        /** @And a repository using that layout */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            tableLayout: $tableLayout,
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And an aggregate identified by more than one field */
        $aggregateId = new AppointmentId(tenantId: 'tenant-1', practitionerId: 'practitioner-7');

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an event of that aggregate */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecord::from(
                event: new OrderPlaced(),
                aggregateId: $aggregateId,
                aggregateType: 'Appointment',
                aggregateVersion: AggregateVersion::first()
            )
        ]));

        /** @Then the column stores the text that it made from the whole identity */
        self::assertSame(
            '{"tenantId":"tenant-1","practitionerId":"practitioner-7"}',
            self::$connection->fetchOne('SELECT aggregate_id FROM appointment_outbox')
        );
    }

    public function testPushWhenTwoTranslatorsSupportSameEventThenFirstTranslatorWins(): void
    {
        /** @Given a repository with two translators both supporting order placed, and a matching serializer */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [
                new OrderPlacedTranslator(),
                new DuplicateOrderPlacedTranslator()
            ])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing an order placed record */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then the persisted event_type reflects the first translator's output */
        self::assertSame('OrderShipped', self::$connection->fetchOne('SELECT event_type FROM outbox_events LIMIT 1'));
    }

    public function testPushWhenAllColumnNamesAreCustomThenRecordStoredInCustomColumns(): void
    {
        /** @Given a layout with all column names customized */
        $tableLayout = TableLayout::builder()
            ->withTableName(tableName: 'custom_columns_outbox')
            ->withColumns(
                columns: Columns::builder()
                    ->withId(name: 'event_id', type: IdentityColumnType::BINARY)
                    ->withPayload(name: 'event_payload')
                    ->withRevision(name: 'event_revision')
                    ->withCreatedAt(name: 'event_created_at')
                    ->withEventType(name: 'event_event_type')
                    ->withOccurredAt(name: 'event_occurred_at')
                    ->withAggregateId(name: 'event_aggregate_id', type: IdentityColumnType::BINARY)
                    ->withAggregateType(name: 'event_aggregate_type')
                    ->withAggregateVersion(name: 'event_aggregate_version')
                    ->build()
            )
            ->build();

        /** @And any pre-existing table is dropped */
        self::$connection->executeStatement('DROP TABLE IF EXISTS custom_columns_outbox');

        /** @And the custom columns table is registered for cleanup */
        self::registerTableForCleanup(tableName: 'custom_columns_outbox');

        /** @And the table is created with custom column names */
        OutboxTableFactory::createWithBinaryIdentities(
            connection: self::$connection,
            tableLayout: $tableLayout
        );

        /** @And a repository using this layout */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            tableLayout: $tableLayout,
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing a record */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateType: 'Order',
                aggregateVersion: AggregateVersion::of(value: 5)
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then the record is retrievable from the custom table */
        $row = self::$connection->fetchAssociative('SELECT * FROM custom_columns_outbox LIMIT 1');

        /** @And event_id is stored as 16-byte binary */
        self::assertSame(16, strlen($row['event_id']));

        /** @And event_aggregate_id is stored as 16-byte binary */
        self::assertSame(16, strlen($row['event_aggregate_id']));

        /** @And event_aggregate_type is correct */
        self::assertSame('Order', $row['event_aggregate_type']);

        /** @And event_event_type reflects the integration event class */
        self::assertSame('OrderShipped', $row['event_event_type']);

        /** @And event_revision is correct */
        self::assertSame(1, (int)$row['event_revision']);

        /** @And event_aggregate_version is correct */
        self::assertSame(5, (int)$row['event_aggregate_version']);

        /** @And event_payload matches the serializer output */
        self::assertSame('{}', $row['event_payload']);

        /** @And event_occurred_at is stored */
        self::assertNotNull($row['event_occurred_at']);

        /** @And event_created_at is auto-populated by the database */
        self::assertNotNull($row['event_created_at']);
    }

    public function testPushWhenDuplicateAggregateVersionThenDuplicateAggregateVersion(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And a fixed aggregate identity and aggregate version */
        $aggregateId = UuidV4::generate()->toString();

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And a first record is pushed with that aggregate and aggregate version */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateId: $aggregateId,
                aggregateType: 'Order',
                aggregateVersion: AggregateVersion::of(value: 1)
            )
        ]));

        /** @Then an exception indicating a duplicate aggregate version is thrown */
        $this->expectException(DuplicateAggregateVersion::class);
        $this->expectExceptionMessage(
            sprintf('Duplicate aggregate version for <Order/%s> at aggregate version <1>.', $aggregateId)
        );

        /** @When pushing a second record with the same aggregate and aggregate version but a different id */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateId: $aggregateId,
                aggregateType: 'Order',
                aggregateVersion: AggregateVersion::of(value: 1)
            )
        ]));
    }

    public function testPushWhenAnAggregateHasSeveralEventsThenTheRelayReadsThemInOrder(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing twenty events of one aggregate */
        $repository->push(records: EventRecords::createFrom(elements: array_map(
            static fn(int $version): EventRecord => EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateId: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e',
                aggregateType: 'Order',
                aggregateVersion: AggregateVersion::of(value: $version)
            ),
            range(1, 20)
        )));

        /** @Then the query of the relay gives them in the order of their versions */
        self::assertSame(
            range(1, 20),
            self::$connection->fetchFirstColumn('SELECT aggregate_version FROM outbox_events ORDER BY created_at, id')
        );

        /** @And they were written at the same instant */
        self::assertSame(
            1,
            self::$connection->fetchOne('SELECT COUNT(DISTINCT created_at) FROM outbox_events')
        );
    }

    #[DataProvider('groupsOfRecordsDataProvider')]
    public function testPushWhenRecordsAreGroupedThenEachInsertIsPreparedOnceForItsSize(
        array $records,
        Columns $columns,
        int $prepared,
        int $executed
    ): void {
        /** @Given a connection */
        $connection = $this->createMock(Connection::class);

        /** @And the connection has an active transaction */
        $connection->method('isTransactionActive')->willReturn(true);

        /** @And a prepared statement */
        $statement = $this->createMock(Statement::class);

        /** @Then the connection prepares one insert for each size */
        $connection->expects(self::exactly($prepared))->method('prepare')->willReturn($statement);

        /** @And one is executed for each group */
        $statement->expects(self::exactly($executed))->method('executeStatement');

        /** @When pushing the records */
        new DoctrineOutboxRepository(
            connection: $connection,
            serializers: PayloadSerializers::createFromEmpty(),
            tableLayout: TableLayout::builder()->withColumns(columns: $columns)->build(),
            translators: IntegrationEventTranslators::createFromEmpty()
        )->push(records: EventRecords::createFrom(elements: $records));
    }

    public function testPushWhenReflectionPayloadSerializerThenEventPropertiesAreEncoded(): void
    {
        /** @Given a repository with a translator and a reflection payload serializer */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new PayloadSerializerReflection()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing a record */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then an integration event without properties is written as an empty object */
        self::assertSame('{}', self::$connection->fetchOne('SELECT payload FROM outbox_events LIMIT 1'));
    }

    public function testPushWhenSameUntranslatedRecordPushedTwiceThenDuplicateOutboxEvent(): void
    {
        /** @Given a repository with no translators and no serializers */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And a record without a matching translator */
        $records = EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new InventoryReserved(sku: 'SKU-1', quantity: 3),
                aggregateType: 'Inventory'
            )
        ]);

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And the record is pushed once */
        $repository->push(records: $records);

        /** @Then an exception indicating a duplicate event is thrown */
        $this->expectException(DuplicateOutboxEvent::class);

        /** @When pushing the same record again */
        $repository->push(records: $records);
    }

    public function testPushWhenUniqueConstraintOnEventIdThenDuplicateOutboxEventIsThrown(): void
    {
        /** @Given a connection with an active transaction */
        $connection = self::createConfiguredStub(Connection::class, ['isTransactionActive' => true]);

        /** @And a prepared statement */
        $statement = self::createStub(Statement::class);

        /** @And the connection prepares it */
        $connection->method('prepare')->willReturn($statement);

        /** @And the statement raises a duplicate event id violation */
        $statement->method('executeStatement')->willThrowException(
            new UniqueConstraintViolationException(
                new DriverExceptionStub('Duplicate entry for key PRIMARY'),
                null
            )
        );

        /** @Then a duplicate outbox event exception is thrown */
        $this->expectException(DuplicateOutboxEvent::class);
        $this->expectExceptionMessageMatches('/Event with id <.+> already exists in outbox\./');

        /** @When pushing the record */
        new DoctrineOutboxRepository(
            connection: $connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        )->push(
            records: EventRecords::createFrom(elements: [
                EventRecordFactory::create(
                    event: new OrderPlaced(),
                    aggregateType: 'Order'
                )
            ])
        );
    }

    public function testPushWhenNonUuidAggregateIdWithStringTypeThenStoredAsOriginalString(): void
    {
        /** @Given a layout with STRING identity columns */
        $tableLayout = TableLayout::builder()
            ->withTableName(tableName: 'string_outbox')
            ->withColumns(
                columns: Columns::builder()
                    ->withId(name: 'id', type: IdentityColumnType::STRING)
                    ->withAggregateId(name: 'aggregate_id', type: IdentityColumnType::STRING)
                    ->build()
            )
            ->build();

        /** @And any pre-existing string outbox table is dropped */
        self::$connection->executeStatement('DROP TABLE IF EXISTS string_outbox');

        /** @And the string outbox table is registered for cleanup */
        self::registerTableForCleanup(tableName: 'string_outbox');

        /** @And the string outbox table is created */
        OutboxTableFactory::createWithStringIdentities(
            connection: self::$connection,
            tableLayout: $tableLayout
        );

        /** @And a repository using the string layout */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            tableLayout: $tableLayout,
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And a non-UUID aggregate identity */
        $aggregateId = 'ord-1';

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing a record with a non-UUID aggregate id */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateId: $aggregateId,
                aggregateType: 'Order'
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then the aggregate_id is stored as the original string */
        self::assertSame($aggregateId, self::$connection->fetchOne('SELECT aggregate_id FROM string_outbox LIMIT 1'));
    }

    public function testPushWhenTheIdsOfAnAggregateDescendThenTheRelayReadsTheEventsInOrder(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing two events of one aggregate, whose second id sorts before the first */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                id: AnyUuid::fromString(value: '018f8e94-1c2a-7000-8000-000000000002'),
                event: new OrderPlaced(),
                aggregateId: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e',
                aggregateType: 'Order'
            ),
            EventRecordFactory::create(
                id: AnyUuid::fromString(value: '018f8e94-1c2a-7000-8000-000000000001'),
                event: new OrderPlaced(),
                aggregateId: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e',
                aggregateType: 'Order',
                aggregateVersion: AggregateVersion::of(value: 2)
            )
        ]));

        /** @Then the query of the relay gives them in the order of their versions */
        self::assertSame(
            [1, 2],
            self::$connection->fetchFirstColumn('SELECT aggregate_version FROM outbox_events ORDER BY created_at, id')
        );
    }

    public function testPushWhenRealEventualAggregateRootThenEventRecordIsPersistedCorrectly(): void
    {
        /** @Given a repository with a translator and a reflection payload serializer */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new PayloadSerializerReflection()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing the aggregate's recorded events */
        $repository->push(records: Order::place(orderId: UuidV4::generate()->toString())->pullEvents());

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then one outbox record is persisted */
        self::assertSame(1, (int)self::$connection->fetchOne('SELECT COUNT(*) FROM outbox_events'));

        /** @And the aggregate type is Order */
        self::assertSame('Order', self::$connection->fetchOne('SELECT aggregate_type FROM outbox_events LIMIT 1'));
    }

    public function testPushWhenMultipleSerializersAndSecondMatchesThenCorrectSerializerIsUsed(): void
    {
        /** @Given a repository with translators for both event types and matching serializers */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [
                new OrderPlacedSerializer(),
                new RefundIssuedSerializer()
            ]),
            translators: IntegrationEventTranslators::createFrom(elements: [
                new OrderPlacedTranslator(),
                new RefundIssuedTranslator()
            ])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When pushing a refund event */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new RefundIssued(),
                aggregateType: 'Refund'
            )
        ]));

        /** @And the transaction is committed */
        self::$connection->commit();

        /** @Then the payload is from the refund serializer */
        self::assertSame(
            '{"type": "refund"}',
            self::$connection->fetchOne('SELECT payload FROM outbox_events LIMIT 1')
        );
    }

    public function testPushWhenOneOfSeveralEventIdsAlreadyExistsThenTheExceptionNamesTheRange(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And an event is already in the outbox */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                id: AnyUuid::fromString(value: '018f8e94-1c2a-7000-8000-000000000002'),
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]));

        /** @Then an exception that names the first and the last id is thrown */
        $this->expectException(DuplicateOutboxEvent::class);
        $this->expectExceptionMessage(
            sprintf(
                'One of the events from id <%s> to id <%s> already exists in outbox.',
                '018f8e94-1c2a-7000-8000-000000000001',
                '018f8e94-1c2a-7000-8000-000000000002'
            )
        );

        /** @When pushing two events of another aggregate, the second one with the repeated id */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                id: AnyUuid::fromString(value: '018f8e94-1c2a-7000-8000-000000000001'),
                event: new OrderPlaced(),
                aggregateId: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e',
                aggregateType: 'Order'
            ),
            EventRecordFactory::create(
                id: AnyUuid::fromString(value: '018f8e94-1c2a-7000-8000-000000000002'),
                event: new OrderPlaced(),
                aggregateId: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e',
                aggregateType: 'Order',
                aggregateVersion: AggregateVersion::of(value: 2)
            )
        ]));
    }

    public function testPushWhenRepeatedVersionAndIdentityWrapsUuidThenDuplicateAggregateVersion(): void
    {
        /** @Given a repository */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And an aggregate identity that wraps a Uuid */
        $aggregateId = new PaymentId(value: AnyUuid::fromString(value: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e'));

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And the first version of the aggregate is already in the outbox */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecord::from(
                event: new OrderPlaced(),
                aggregateId: $aggregateId,
                aggregateType: 'Payment',
                aggregateVersion: AggregateVersion::first()
            )
        ]));

        /** @Then an exception that names the identity is thrown */
        $this->expectException(DuplicateAggregateVersion::class);
        $this->expectExceptionMessage(
            'Duplicate aggregate version for <Payment/018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e> at aggregate version <1>.'
        );

        /** @When pushing another event with the same aggregate version */
        $repository->push(records: EventRecords::createFrom(elements: [
            EventRecord::from(
                event: new OrderPlaced(),
                aggregateId: $aggregateId,
                aggregateType: 'Payment',
                aggregateVersion: AggregateVersion::first()
            )
        ]));
    }

    public function testPushWhenTranslatorMatchesButNoSerializerThenPayloadSerializerNotConfigured(): void
    {
        /** @Given a repository with a translator but no serializer that matches the produced integration event */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And a record to push */
        $records = EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new OrderPlaced(),
                aggregateType: 'Order'
            )
        ]);

        /** @Then an exception indicating no serializer is configured is thrown */
        $this->expectException(PayloadSerializerNotConfigured::class);
        $this->expectExceptionMessage(
            'No payload serializer configured for event class <Test\TinyBlocks\Outbox\Models\OrderShipped>.'
        );

        /** @When pushing the record */
        $repository->push(records: $records);
    }

    public function testPushWhenUntranslatedDomainEventPayloadIsNotEncodableThenInvalidPayloadJson(): void
    {
        /** @Given a repository with no translators and no serializers */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFromEmpty(),
            translators: IntegrationEventTranslators::createFromEmpty()
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And a domain event whose payload cannot be encoded as JSON */
        $records = EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new InventoryReserved(sku: "\xB1\x31", quantity: 1),
                aggregateType: 'Inventory'
            )
        ]);

        /** @Then an exception indicating invalid JSON payload is thrown */
        $this->expectException(InvalidPayloadJson::class);

        /** @When pushing the record */
        $repository->push(records: $records);
    }

    public function testPushWhenUniqueConstraintWithCustomNameThenDuplicateAggregateVersionIsThrown(): void
    {
        /** @Given a connection with an active transaction */
        $connection = self::createConfiguredStub(Connection::class, ['isTransactionActive' => true]);

        /** @And a custom table layout with a distinct unique constraint name */
        $tableLayout = TableLayout::builder()
            ->withUniqueConstraint(name: 'unq_custom_outbox_aggregate_version')
            ->build();

        /** @And a prepared statement */
        $statement = self::createStub(Statement::class);

        /** @And the connection prepares it */
        $connection->method('prepare')->willReturn($statement);

        /** @And the statement raises a violation on the custom constraint name */
        $statement->method('executeStatement')->willThrowException(
            new UniqueConstraintViolationException(
                new DriverExceptionStub('Duplicate entry for key unq_custom_outbox_aggregate_version'),
                null
            )
        );

        /** @Then a duplicate aggregate version exception is thrown */
        $this->expectException(DuplicateAggregateVersion::class);

        /** @When pushing a record with the custom table layout */
        new DoctrineOutboxRepository(
            connection: $connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            tableLayout: $tableLayout,
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        )->push(
            records: EventRecords::createFrom(elements: [
                EventRecordFactory::create(
                    event: new OrderPlaced(),
                    aggregateType: 'Order'
                )
            ])
        );
    }

    public function testPushWhenUniqueConstraintOnAggregateVersionThenDuplicateAggregateVersionIsThrown(): void
    {
        /** @Given a connection with an active transaction */
        $connection = self::createConfiguredStub(Connection::class, ['isTransactionActive' => true]);

        /** @And a prepared statement */
        $statement = self::createStub(Statement::class);

        /** @And the connection prepares it */
        $connection->method('prepare')->willReturn($statement);

        /** @And the statement raises an aggregate version constraint violation */
        $statement->method('executeStatement')->willThrowException(
            new UniqueConstraintViolationException(
                new DriverExceptionStub(
                    'Duplicate entry for key unq_outbox_events_aggregate_type_aggregate_id_aggregate_version'
                ),
                null
            )
        );

        /** @Then a duplicate aggregate version exception is thrown */
        $this->expectException(DuplicateAggregateVersion::class);
        $this->expectExceptionMessage(
            'Duplicate aggregate version for <Order/6ba7b810-9dad-11d1-80b4-00c04fd430c8> at aggregate version <1>.'
        );

        /** @When pushing the record */
        new DoctrineOutboxRepository(
            connection: $connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
        )->push(
            records: EventRecords::createFrom(elements: [
                EventRecordFactory::create(
                    event: new OrderPlaced(),
                    aggregateId: '6ba7b810-9dad-11d1-80b4-00c04fd430c8',
                    aggregateType: 'Order'
                )
            ])
        );
    }

    public function testPushWhenSerializerDoesNotSupportIntegrationEventThenPayloadSerializerNotConfigured(): void
    {
        /** @Given a repository with a refund translator but only an order serializer */
        $repository = new DoctrineOutboxRepository(
            connection: self::$connection,
            serializers: PayloadSerializers::createFrom(elements: [new OrderPlacedSerializer()]),
            translators: IntegrationEventTranslators::createFrom(elements: [new RefundIssuedTranslator()])
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And a refund event that the order serializer does not support */
        $records = EventRecords::createFrom(elements: [
            EventRecordFactory::create(
                event: new RefundIssued(),
                aggregateType: 'Refund'
            )
        ]);

        /** @Then an exception indicating no serializer is configured is thrown */
        $this->expectException(PayloadSerializerNotConfigured::class);
        $this->expectExceptionMessage(
            'No payload serializer configured for event class <Test\TinyBlocks\Outbox\Models\RefundCompleted>.'
        );

        /** @When pushing the unsupported event */
        $repository->push(records: $records);
    }

    public static function groupsOfRecordsDataProvider(): array
    {
        $default = Columns::default();
        $orderId = '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e';
        $orderPlaced = static fn(int $version): EventRecord => EventRecordFactory::create(
            event: new OrderPlaced(),
            aggregateId: $orderId,
            aggregateType: 'Order',
            aggregateVersion: AggregateVersion::of(value: $version)
        );
        $orderPlacedWithId = static fn(string $id): EventRecord => EventRecordFactory::create(
            id: AnyUuid::fromString(value: $id),
            event: new OrderPlaced(),
            aggregateId: $orderId,
            aggregateType: 'Order'
        );
        $inventoryReserved = static fn(int $payloadBytes): EventRecord => EventRecordFactory::create(
            event: new InventoryReserved(
                sku: str_repeat('a', ($payloadBytes - strlen('{"sku":"","quantity":1}'))),
                quantity: 1
            ),
            aggregateId: $orderId,
            aggregateType: 'Inventory'
        );

        return [
            'as many as fit in one insert'      => [array_map($orderPlaced, range(1, 100)), $default, 1, 1],
            'one more than fits'                => [array_map($orderPlaced, range(1, 101)), $default, 2, 2],
            'twice as many and one more'        => [array_map($orderPlaced, range(1, 201)), $default, 2, 3],
            'payloads that fit'                 => [
                [$inventoryReserved(524_288), $inventoryReserved(500_000), $inventoryReserved(24_288)],
                $default,
                1,
                1
            ],
            'payloads one byte too large'       => [
                [$inventoryReserved(524_288), $inventoryReserved(500_000), $inventoryReserved(24_289)],
                $default,
                2,
                2
            ],
            'another aggregate type'            => [
                [$orderPlaced(1), $inventoryReserved(100)],
                $default,
                1,
                2
            ],
            'random id after another'           => [
                [
                    $orderPlacedWithId('018f8e94-1c2a-7000-8000-000000000001'),
                    $orderPlacedWithId('550e8400-e29b-41d4-a716-446655440000')
                ],
                $default,
                1,
                2
            ],
            'random id before another'          => [
                [
                    $orderPlacedWithId('00000000-e29b-41d4-a716-446655440000'),
                    $orderPlacedWithId('018f8e94-1c2a-7000-8000-000000000001')
                ],
                $default,
                1,
                2
            ],
            'version 6 ids in order'            => [
                [
                    $orderPlacedWithId('1f0a1b2c-3d4e-6000-8000-000000000001'),
                    $orderPlacedWithId('1f0a1b2c-3d4e-6000-8000-000000000002')
                ],
                $default,
                1,
                1
            ],
            'id without version after another'  => [
                [
                    $orderPlacedWithId('018f8e94-1c2a-7000-8000-000000000001'),
                    $orderPlacedWithId('ffffffff-ffff-ffff-ffff-ffffffffffff')
                ],
                $default,
                1,
                2
            ],
            'id without version before another' => [
                [
                    $orderPlacedWithId('00000000-0000-0000-0000-000000000000'),
                    $orderPlacedWithId('018f8e94-1c2a-7000-8000-000000000001')
                ],
                $default,
                1,
                2
            ],
            'repeated id'                       => [array_fill(0, 2, $orderPlaced(1)), $default, 1, 2],
            'custom column of the event id'     => [
                array_map($orderPlaced, range(1, 2)),
                Columns::from(
                    id: new JsonIdentityColumn(name: 'id'),
                    payload: 'payload',
                    revision: 'revision',
                    createdAt: 'created_at',
                    eventType: 'event_type',
                    occurredAt: 'occurred_at',
                    aggregateId: IdentityColumnType::BINARY->toColumn(name: 'aggregate_id'),
                    aggregateType: 'aggregate_type',
                    aggregateVersion: 'aggregate_version'
                ),
                1,
                2
            ]
        ];
    }
}
