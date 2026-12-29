<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use TinyBlocks\Outbox\DoctrineInboxRepository;
use TinyBlocks\Outbox\Exceptions\EventAlreadyProcessed;
use TinyBlocks\Outbox\Exceptions\IdentityIsNotUuid;
use TinyBlocks\Outbox\Exceptions\InboxRequiresActiveTransaction;
use TinyBlocks\Outbox\Schema\IdentityColumnType;
use TinyBlocks\Outbox\Schema\InboxTableLayout;

final class DoctrineInboxRepositoryTest extends IntegrationTestCase
{
    private const string EVENT_ID = '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e';

    protected function setUp(): void
    {
        self::registerTableForCleanup(tableName: 'inbox_events');
        InboxTableFactory::create(
            connection: self::$connection,
            eventIdType: 'BINARY(16)',
            tableLayout: InboxTableLayout::default()
        );
    }

    public function testRegisterThenTheEventIsStored(): void
    {
        /** @Given an inbox */
        $inbox = new DoctrineInboxRepository(connection: self::$connection);

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When registering an event */
        $inbox->register(eventId: self::EVENT_ID, producer: 'payment', eventType: 'PaymentConfirmed');

        /** @Then its row has the bytes of the identifier, the producer, and the type */
        self::assertSame(
            ['018F8E941C2A7C3D9B4E5F6A7B8C9D0E', 'payment', 'PaymentConfirmed'],
            self::$connection->fetchNumeric('SELECT HEX(event_id), producer, event_type FROM inbox_events')
        );
    }

    public function testRegisterWhenLayoutIsCustomThenTheGivenNamesAreUsed(): void
    {
        /** @Given a layout with names of its own and an identifier stored as text */
        $tableLayout = InboxTableLayout::default()
            ->withEventId(name: 'message_id', type: IdentityColumnType::STRING)
            ->withProducer(name: 'source')
            ->withEventType(name: 'kind')
            ->withTableName(tableName: 'received_messages');

        /** @And its table */
        self::registerTableForCleanup(tableName: 'received_messages');
        InboxTableFactory::create(
            connection: self::$connection,
            eventIdType: 'VARCHAR(120)',
            tableLayout: $tableLayout
        );

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @When registering an event whose identifier is not a UUID */
        new DoctrineInboxRepository(connection: self::$connection, tableLayout: $tableLayout)
            ->register(eventId: 'evt_01J8ZC2M0F', producer: 'messaging', eventType: 'ClientResponse');

        /** @Then its row has the given values */
        self::assertSame(
            ['evt_01J8ZC2M0F', 'messaging', 'ClientResponse'],
            self::$connection->fetchNumeric('SELECT message_id, source, kind FROM received_messages')
        );
    }

    public function testRegisterWhenEventIsRepeatedThenEventAlreadyProcessed(): void
    {
        /** @Given an inbox */
        $inbox = new DoctrineInboxRepository(connection: self::$connection);

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @And an event that was already registered */
        $inbox->register(eventId: self::EVENT_ID, producer: 'payment', eventType: 'PaymentConfirmed');

        try {
            /** @When registering it again */
            $inbox->register(eventId: self::EVENT_ID, producer: 'payment', eventType: 'PaymentConfirmed');
            self::fail('EventAlreadyProcessed was expected.');
        } catch (EventAlreadyProcessed $exception) {
            /** @Then the exception has the event */
            self::assertSame(self::EVENT_ID, $exception->eventId);

            /** @And its producer */
            self::assertSame('payment', $exception->producer);

            /** @And the violation reported by the database */
            self::assertInstanceOf(UniqueConstraintViolationException::class, $exception->getPrevious());
        }
    }

    public function testRegisterWhenColumnIsBinaryThenTheBytesAreNotBoundAsText(): void
    {
        /** @Given a connection to SQLite, which keeps the type of each parameter */
        $connection = DriverManager::getConnection(params: ['driver' => 'pdo_sqlite', 'memory' => true]);

        /** @And an inbox table */
        $connection->executeStatement('CREATE TABLE inbox_events (event_id BLOB, producer TEXT, event_type TEXT)');

        /** @And the connection has an active transaction */
        $connection->beginTransaction();

        /** @When registering an event */
        new DoctrineInboxRepository(connection: $connection)
            ->register(eventId: self::EVENT_ID, producer: 'payment', eventType: 'PaymentConfirmed');

        /** @Then only the identifier is binary */
        self::assertSame(
            ['blob', 'text', 'text'],
            $connection->fetchNumeric('SELECT typeof(event_id), typeof(producer), typeof(event_type) FROM inbox_events')
        );
    }

    public function testRegisterWhenIdentifierIsNotUuidInBinaryColumnThenIdentityIsNotUuid(): void
    {
        /** @Given an inbox with a binary column for the identifier */
        $inbox = new DoctrineInboxRepository(connection: self::$connection);

        /** @And the connection has an active transaction */
        self::$connection->beginTransaction();

        /** @Then an exception that names the column is thrown */
        $this->expectException(IdentityIsNotUuid::class);
        $this->expectExceptionMessage('Column <event_id> stores only UUIDs.');

        /** @When registering an event whose identifier is another text */
        $inbox->register(eventId: 'evt_01J8ZC2M0F', producer: 'messaging', eventType: 'ClientResponse');
    }

    public function testRegisterWhenThereIsNoTransactionThenInboxRequiresActiveTransaction(): void
    {
        /** @Given an inbox on a connection without an open transaction */
        $inbox = new DoctrineInboxRepository(connection: self::$connection);

        /** @Then an exception indicating the missing transaction is thrown */
        $this->expectException(InboxRequiresActiveTransaction::class);
        $this->expectExceptionMessage('register() must be called within an active transaction.');

        /** @When registering an event */
        $inbox->register(eventId: self::EVENT_ID, producer: 'payment', eventType: 'PaymentConfirmed');
    }

    public function testRegisterWhenTransactionIsRolledBackThenTheEventCanBeRegisteredAgain(): void
    {
        /** @Given an inbox */
        $inbox = new DoctrineInboxRepository(connection: self::$connection);

        /** @And an event whose effect failed */
        self::$connection->beginTransaction();
        $inbox->register(eventId: self::EVENT_ID, producer: 'payment', eventType: 'PaymentConfirmed');
        self::$connection->rollBack();

        /** @And a new transaction */
        self::$connection->beginTransaction();

        /** @When registering it again */
        $inbox->register(eventId: self::EVENT_ID, producer: 'payment', eventType: 'PaymentConfirmed');

        /** @Then it has a single row */
        self::assertSame(1, self::$connection->fetchOne('SELECT COUNT(*) FROM inbox_events'));
    }
}
