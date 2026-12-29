# Outbox

[![License](https://img.shields.io/badge/license-MIT-green)](https://github.com/tiny-blocks/outbox/blob/main/LICENSE)

* [Overview](#overview)
* [Installation](#installation)
* [How to use](#how-to-use)
    + [Creating the table](#creating-the-table)
        - [Table columns](#table-columns)
        - [MySQL and MariaDB](#mysql-and-mariadb)
        - [PostgreSQL](#postgresql)
    + [Writing](#writing)
        - [DoctrineOutboxRepository](#doctrineoutboxrepository)
        - [push](#push)
        - [InMemoryOutboxRepository](#inmemoryoutboxrepository)
    + [Publishing integration events](#publishing-integration-events)
        - [Events with a translator](#events-with-a-translator)
        - [Events without a translator](#events-without-a-translator)
    + [Payload](#payload)
        - [Default payload](#default-payload)
        - [Transient](#transient)
        - [preservingMicroseconds](#preservingmicroseconds)
        - [withMapper and omittingNulls](#withmapper-and-omittingnulls)
        - [PayloadSerializer](#payloadserializer)
        - [SerializedPayload](#serializedpayload)
    + [Table layout](#table-layout)
        - [TableLayout](#tablelayout)
        - [Columns](#columns)
        - [IdentityColumnType](#identitycolumntype)
        - [IdentityColumn](#identitycolumn)
    + [Reading the outbox from a relay](#reading-the-outbox-from-a-relay)
        - [Marking the published rows](#marking-the-published-rows)
        - [Reading a batch](#reading-a-batch)
        - [Choosing what to publish](#choosing-what-to-publish)
        - [Order and duplicates](#order-and-duplicates)
        - [Removing old rows](#removing-old-rows)
    + [Receiving events](#receiving-events)
        - [Creating the inbox table](#creating-the-inbox-table)
        - [DoctrineInboxRepository](#doctrineinboxrepository)
        - [register](#register)
        - [InboxTableLayout](#inboxtablelayout)
        - [InMemoryInboxRepository](#inmemoryinboxrepository)
        - [Removing old events](#removing-old-events)
* [FAQ](#faq)
* [License](#license)
* [Contributing](#contributing)

## Overview

Saving an aggregate and publishing its events are two separate writes, and a failure between them loses one of the two.
Outbox implements the Transactional Outbox pattern: it writes the events to a table of the same database, in the same
transaction as the aggregate, through Doctrine DBAL.

It does not publish. A separate process, the relay, reads the table and publishes the events, and you provide it. The
aggregates and the events come from [tiny-blocks/building-blocks](https://github.com/tiny-blocks/building-blocks).

On the side of the consumer, the [inbox](#receiving-events) makes an event that arrives twice take effect only once.

Documentation: [tiny-blocks.github.io/outbox](https://tiny-blocks.github.io/outbox/)

## Installation

```bash
composer require tiny-blocks/outbox
```

## How to use

[Create the table](#creating-the-table), and push the events of the aggregate in the transaction that saves its state.

```php
<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use TinyBlocks\BuildingBlocks\Aggregate\EventualAggregateRoot;
use TinyBlocks\BuildingBlocks\Aggregate\EventualAggregateRootBehavior;
use TinyBlocks\BuildingBlocks\Entity\SingleIdentity;
use TinyBlocks\BuildingBlocks\Entity\SingleIdentityBehavior;
use TinyBlocks\BuildingBlocks\Event\DomainEvent;
use TinyBlocks\BuildingBlocks\Event\DomainEventBehavior;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslators;
use TinyBlocks\Outbox\DoctrineOutboxRepository;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;
use TinyBlocks\Uuid\UuidV7;

final readonly class OrderId implements SingleIdentity
{
    use SingleIdentityBehavior;

    public function __construct(public UuidV7 $value)
    {
    }
}

final readonly class OrderPlaced implements DomainEvent
{
    use DomainEventBehavior;

    public function __construct(public string $item)
    {
    }

    public function eventType(): string
    {
        return 'OrderPlaced';
    }
}

final class Order implements EventualAggregateRoot
{
    use EventualAggregateRootBehavior;

    private function __construct(private OrderId $id)
    {
    }

    public static function place(OrderId $id, string $item): Order
    {
        $order = new Order(id: $id);
        $order->pushEvent(event: new OrderPlaced(item: $item));

        return $order;
    }
}

$connection = DriverManager::getConnection(params: [
    'host'     => '127.0.0.1',
    'user'     => 'app',
    'driver'   => 'pdo_mysql',
    'dbname'   => 'app',
    'password' => 'app'
]);

$serializers = PayloadSerializers::createFrom(elements: [new PayloadSerializerReflection()]);
$translators = IntegrationEventTranslators::createFromEmpty();
$outbox = new DoctrineOutboxRepository(connection: $connection, serializers: $serializers, translators: $translators);

$order = Order::place(id: new OrderId(value: UuidV7::generate()), item: 'book');

# transactional() commits at the end, and rolls back when an exception is thrown.
$connection->transactional(static function () use ($order, $outbox): void {
    # Save the state of the order here, through the same connection.
    $outbox->push(records: $order->pullEvents());
});

$connection->fetchOne('SELECT event_type FROM outbox_events'); # OrderPlaced
$connection->fetchOne('SELECT payload FROM outbox_events');    # {"item": "book"}
```

The short examples below use the same imports, classes, and variables.

### Creating the table

The library does not create the table. Add it in a migration of your own.

#### Table columns

| Column              | Content                                                                             |
|---------------------|-------------------------------------------------------------------------------------|
| `id`                | The UUID of the event. Consumers use it to ignore a repeated event.                 |
| `payload`           | The fields of the event, as a JSON object.                                          |
| `revision`          | The revision of the fields of the event, starting at `1`.                           |
| `event_type`        | The name of the event, such as `OrderPlaced`.                                       |
| `occurred_at`       | The moment the event happened, in UTC with microseconds.                            |
| `aggregate_id`      | The identity of the aggregate.                                                      |
| `aggregate_type`    | The short class name of the aggregate, such as `Order`.                             |
| `aggregate_version` | The position of the event in the history of its aggregate.                          |
| `created_at`        | The moment the row was inserted. The database fills it, and the library never does. |

The unique constraint finds two processes that changed the same version of an aggregate at the same time. **Without it,
one change overwrites the other and nobody notices.**

#### MySQL and MariaDB

```sql
CREATE TABLE outbox_events
(
    id                BINARY(16)   NOT NULL,
    payload           JSON         NOT NULL,
    revision          INT          NOT NULL,
    event_type        VARCHAR(255) NOT NULL,
    occurred_at       TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    aggregate_id      BINARY(16)   NOT NULL,
    aggregate_type    VARCHAR(255) NOT NULL,
    aggregate_version BIGINT       NOT NULL,
    created_at        TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    CONSTRAINT unq_outbox_events_aggregate_type_aggregate_id_aggregate_version
        UNIQUE (aggregate_type, aggregate_id, aggregate_version)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4;
```

* **Keep every session in UTC with `SET time_zone = '+00:00'`, the one of the relay too.** In another time zone
  `occurred_at` is read hours off, and in one with daylight saving time it can be stored one hour off.
* **Keep the default of `occurred_at`.** Without it, a server with `explicit_defaults_for_timestamp = OFF`, the default
  of MariaDB before 10.10, overwrites the moment of the event when the relay marks the row.
* MySQL needs version 8.0.19 or later.
* When the connection to MariaDB sets `serverVersion`, write the one of MariaDB, such as `11.8.2-MariaDB`.

#### PostgreSQL

```sql
CREATE TABLE outbox_events
(
    id                UUID           NOT NULL,
    payload           JSONB          NOT NULL,
    revision          INTEGER        NOT NULL,
    event_type        VARCHAR(255)   NOT NULL,
    occurred_at       TIMESTAMPTZ(6) NOT NULL,
    aggregate_id      UUID           NOT NULL,
    aggregate_type    VARCHAR(255)   NOT NULL,
    aggregate_version BIGINT         NOT NULL,
    created_at        TIMESTAMPTZ(6) NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (id),
    CONSTRAINT unq_outbox_events_aggregate_type_aggregate_id_aggregate_version
        UNIQUE (aggregate_type, aggregate_id, aggregate_version)
);
```

* A `UUID` column receives text, so set both identities to `STRING`, as shown in [Columns](#columns). To keep the
  default `BINARY`, declare both columns as `BYTEA`.
* Keep the default of `created_at`, because the relay reads the rows in that order. `CURRENT_TIMESTAMP` would be the
  start of the transaction.
* `JSONB` refuses the null character (`\u0000`) and does not keep the order of the keys. Use `JSON` when that matters.

### Writing

#### DoctrineOutboxRepository

Writes the events through a connection of Doctrine DBAL. Give it the same connection that saves the aggregate.

| Parameter     | Content                                                                                    |
|---------------|--------------------------------------------------------------------------------------------|
| `connection`  | The Doctrine DBAL connection.                                                              |
| `serializers` | How the [payload](#payloadserializer) of an integration event is written.                  |
| `translators` | Which events become [integration events](#publishing-integration-events). It can be empty. |
| `tableLayout` | The [names in your table](#table-layout). Omit it when they are the ones above.            |

In your classes, depend on the interface `TinyBlocks\Outbox\OutboxRepository`, which declares only `push`.

#### push

Writes one row for each event, in the order of the records. Consecutive events of one aggregate share an insert of up to
100 rows and 1 MiB of payload. The library opens no transaction, because the events must be committed or lost together
with the state of the aggregate. It also does not retry.

```php
$order = Order::place(id: new OrderId(value: UuidV7::generate()), item: 'pen');
$connection->transactional(static fn() => $outbox->push(records: $order->pullEvents()));
```

Roll back when `push` throws. Then load the aggregate again before a new attempt, because `pullEvents` already emptied
it. It raises these exceptions of `TinyBlocks\Outbox\Exceptions`, except `InvalidEventType`, which is in
`TinyBlocks\BuildingBlocks\Exceptions`:

| Raises                            | When                                                                           |
|-----------------------------------|--------------------------------------------------------------------------------|
| `OutboxRequiresActiveTransaction` | There is no open transaction.                                                  |
| `DuplicateAggregateVersion`       | Another process already wrote this version of the aggregate.                   |
| `DuplicateOutboxEvent`            | An event with the same `id` is already in the table.                           |
| `InvalidPayloadJson`              | The [payload](#serializedpayload) is not valid JSON, or cannot be encoded.     |
| `IdentityIsNotUuid`               | The identity is not a UUID, and its [column](#identitycolumntype) is `BINARY`. |
| `PayloadSerializerNotConfigured`  | No [serializer](#payloadserializer) supports the integration event.            |
| `InvalidEventType`                | The class name of the integration event is not a valid event type.             |
| `UnsupportedAggregateIdentity`    | The value of the [identity](#identitycolumntype) does not fit in one column.   |

Other database errors, such as a deadlock or a lost connection, are the exceptions of Doctrine DBAL. To retry after one
of them, run the whole transaction again, from the loading of the aggregate.

**The two duplicate exceptions name the events of the refused insert, and not the repeated one.** With several events,
the message has the first and the last version, or the first and the last `id`, and `$aggregateVersion` is the first
version. The previous exception has the message of the database, which may cut the repeated value short.

#### InMemoryOutboxRepository

`TinyBlocks\Outbox\InMemoryOutboxRepository` keeps the records in memory, for your tests. `records` returns them in the
order they were received.

```php
$inMemory = InMemoryOutboxRepository::create();
$inMemory->push(records: Order::place(id: new OrderId(value: UuidV7::generate()), item: 'ink')->pullEvents());
$inMemory->records()->count(); # 1
```

It requires no transaction, accepts a repeated version, and neither translates nor serializes. Test on a database what
reaches the table.

### Publishing integration events

A translator turns a domain event, which is internal to your model, into an integration event, which is the contract
that other systems read.

#### Events with a translator

The row takes the type, the revision, and the payload of the integration event. The first translator that supports the
record is used.

```php
<?php

declare(strict_types=1);

use TinyBlocks\BuildingBlocks\Event\EventRecord;
use TinyBlocks\BuildingBlocks\Event\IntegrationEvent;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventBehavior;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslator;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslators;

final readonly class PurchaseReceived implements IntegrationEvent
{
    use IntegrationEventBehavior;

    public function __construct(public string $product)
    {
    }
}

final readonly class OrderPlacedTranslator implements IntegrationEventTranslator
{
    public function supports(EventRecord $record): bool
    {
        return $record->event instanceof OrderPlaced;
    }

    public function translate(EventRecord $record): IntegrationEvent
    {
        return new PurchaseReceived(product: $record->event->item);
    }
}

$translators = IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()]);
```

With these `translators` in the repository, the order of the main example is stored with the `event_type`
`PurchaseReceived` and the payload `{"product": "book"}`.

`event_type` is the short class name of the integration event, so renaming the class changes the contract. When its
fields change, override `revision` to return `TinyBlocks\BuildingBlocks\Event\Revision::of(value: 2)`. Consumers can
then tell the two forms apart, and convert the old one with the
[upcasters of building-blocks](https://github.com/tiny-blocks/building-blocks#upcasting).

#### Events without a translator

The row carries the domain event itself, with its own type, revision, and [default payload](#default-payload). It is
stored for the unique constraint to work, and it is not a contract, so
[do not let the relay publish it](#choosing-what-to-publish).

### Payload

#### Default payload

The payload is a JSON object with **every property of the event that has a value, the private and protected ones
included**. It is `{}` for an event without properties. The repository writes it for the events without a translator,
and `PayloadSerializerReflection` writes it for the integration events.

```php
<?php

declare(strict_types=1);

use TinyBlocks\Mapper\Transient;
use TinyBlocks\Outbox\Serialization\SerializedPayload;

enum Plan: string
{
    case ANNUAL = 'annual';
}

final readonly class CustomerRegistered
{
    public function __construct(
        public Plan $plan,
        private string $customerId,
        public DateTimeImmutable $registeredAt,
        #[Transient] private string $document
    ) {
    }
}

$event = new CustomerRegistered(
    plan: Plan::ANNUAL,
    customerId: 'cus-1',
    registeredAt: new DateTimeImmutable('2026-02-13T08:49:44.931408+00:00'),
    document: '123.456.789-00'
);

SerializedPayload::fromEvent(event: $event)->toJson();
# {"plan":"annual","customerId":"cus-1","registeredAt":"2026-02-13T08:49:44+00:00"}
```

| Property                                 | In the payload                                                                                                                                                        |
|------------------------------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| Scalar or `null`                         | Its value.                                                                                                                                                            |
| Array or collection                      | A list, or an object when the keys are not a sequence from zero.                                                                                                      |
| Backed enum, pure enum                   | Its value, or its name.                                                                                                                                               |
| `DateTimeInterface`                      | ISO 8601 text, in seconds.                                                                                                                                            |
| `Utc` of building-blocks                 | ISO 8601 text, with microseconds.                                                                                                                                     |
| UUID of `tiny-blocks/uuid`               | Its text.                                                                                                                                                             |
| `DateInterval`                           | ISO 8601 duration, such as `P1DT2H`.                                                                                                                                  |
| Value object with one property           | That value. A collection, a UUID typed as the `Uuid` interface, a `DateInterval`, a `DateTimeZone`, a URI, or an object with several properties stays under its name. |
| Value object with two or more properties | An object keyed by property name.                                                                                                                                     |

To write a list after elements were removed from a collection, put its `discardingKeys()` in the event, a method of
`tiny-blocks/collection` 2.8.

#### Transient

Mark with `TinyBlocks\Mapper\Transient` a property that must not be stored, such as personal data or a secret. It is
`document` in the example above.

#### preservingMicroseconds

Returns a copy that writes the native dates, and the `Instant` and the `Period` of `tiny-blocks/time`, with
microseconds, such as `2026-02-13T08:49:44.931408+00:00`. The repository has one for the events without a translator,
and the serializer has one for the integration events.

```php
$precise = $outbox->preservingMicroseconds();
$serializers = PayloadSerializers::createFrom(elements: [new PayloadSerializerReflection()->preservingMicroseconds()]);
```

Before you use it, check that the consumers read a date with a fraction of a second.

#### withMapper and omittingNulls

Return a copy of `PayloadSerializerReflection` that uses your [mapper](https://github.com/tiny-blocks/mapper), or that
leaves out the properties that are `null`. The mapper gives the names of the fields and the form of the values inside
the event. The event itself is always an object. The serializer below writes `packageId` as `package_id`, and no `null`:

```php
<?php

declare(strict_types=1);

use TinyBlocks\Mapper\Mapper;
use TinyBlocks\Mapper\SnakeCase;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;

$serializer = new PayloadSerializerReflection()
    ->withMapper(mapper: Mapper::create()->withNaming(namingStrategy: SnakeCase::create()))
    ->omittingNulls();

$serializers = PayloadSerializers::createFrom(elements: [$serializer]);
```

#### PayloadSerializer

Implement it when an integration event needs another shape. The record gives the event and its `aggregateId`,
`aggregateType`, `aggregateVersion`, and `occurredAt`.

```php
<?php

declare(strict_types=1);

use TinyBlocks\BuildingBlocks\Event\IntegrationEventRecord;
use TinyBlocks\Outbox\Serialization\PayloadSerializer;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;
use TinyBlocks\Outbox\Serialization\SerializedPayload;

final readonly class PurchaseReceivedSerializer implements PayloadSerializer
{
    public function supports(IntegrationEventRecord $record): bool
    {
        return $record->event instanceof PurchaseReceived;
    }

    public function serialize(IntegrationEventRecord $record): SerializedPayload
    {
        return SerializedPayload::fromArray(payload: [
            'product'  => ['name' => $record->event->product],
            'position' => $record->aggregateVersion->value
        ]);
    }
}

$serializers = PayloadSerializers::createFrom(elements: [
    new PurchaseReceivedSerializer(),
    new PayloadSerializerReflection()
]);
```

With these `serializers` in the repository, the payload is `{"product": {"name": "book"}, "position": 1}`.

The first serializer that supports the record is used. `PayloadSerializerReflection` supports every event, so it comes
last. Events without a translator never reach the serializers.

#### SerializedPayload

The JSON text that a serializer returns.

| Method                | Creates it from                                           |
|-----------------------|-----------------------------------------------------------|
| `fromArray(payload:)` | An array, which is encoded.                               |
| `fromEvent(event:)`   | The properties of an object, as the default payload does. |
| `from(payload:)`      | JSON text that is ready.                                  |

```php
SerializedPayload::from(payload: '{"product":"book"}')->toJson(); # {"product":"book"}
```

Raises `InvalidPayloadJson` when the text is not valid JSON, or when the data cannot be encoded. The message tells the
reason and never the content, which can hold personal data.

### Table layout

Pass a layout as the `tableLayout` of the repository when your table differs from the default one. These types are in
`TinyBlocks\Outbox\Schema`, and what you leave out keeps its default.

#### TableLayout

| Method of `TableLayout::builder()` | Default                                                           |
|------------------------------------|-------------------------------------------------------------------|
| `withColumns(columns:)`            | The [columns](#columns) with their default names.                 |
| `withTableName(tableName:)`        | `outbox_events`                                                   |
| `withUniqueConstraint(name:)`      | `unq_outbox_events_aggregate_type_aggregate_id_aggregate_version` |

```php
<?php

declare(strict_types=1);

use TinyBlocks\Outbox\Schema\TableLayout;

$tableLayout = TableLayout::builder()
    ->withTableName(tableName: 'order_events')
    ->withUniqueConstraint(name: 'unq_order_events_version')
    ->build();
```

The name of the constraint must be the one in the database, or a `DuplicateAggregateVersion` is reported as a
`DuplicateOutboxEvent`. PostgreSQL cuts names at 63 characters. SQLite never reports the name, so there it is always a
`DuplicateOutboxEvent`.

The methods of a builder change it and return it, so start a new builder for each layout.

#### Columns

Changes the names of the columns and how the identities are stored. This one is for the `UUID` columns of PostgreSQL,
with another name for the type:

```php
<?php

declare(strict_types=1);

use TinyBlocks\Outbox\Schema\Columns;
use TinyBlocks\Outbox\Schema\IdentityColumnType;
use TinyBlocks\Outbox\Schema\TableLayout;

$columns = Columns::builder()
    ->withId(name: 'id', type: IdentityColumnType::STRING)
    ->withEventType(name: 'kind')
    ->withAggregateId(name: 'aggregate_id', type: IdentityColumnType::STRING)
    ->build();

$tableLayout = TableLayout::builder()->withColumns(columns: $columns)->build();
```

| Parameters       | Methods of `Columns::builder()`                                                                                                |
|------------------|--------------------------------------------------------------------------------------------------------------------------------|
| `name:`, `type:` | `withId`, `withAggregateId`                                                                                                    |
| `name:`          | `withPayload`, `withRevision`, `withEventType`, `withOccurredAt`, `withAggregateType`, `withAggregateVersion`, `withCreatedAt` |

`withCreatedAt` does not change what `push` writes, because the database fills that column. It only gives the name to
code of yours that reads `$columns->createdAt`, such as a migration.

#### IdentityColumnType

| Case                  | Stores                                              | Accepts                              |
|-----------------------|-----------------------------------------------------|--------------------------------------|
| `BINARY`, the default | The 16 bytes of a UUID, less than half of its text. | Only a UUID.                         |
| `STRING`              | The text of the value.                              | Any scalar, `Stringable`, or `Uuid`. |

With `BINARY`, `push` raises `IdentityIsNotUuid` for a value that is not a UUID.

For an integer, a ULID, or any other text, use `STRING` and a text column. On MySQL and MariaDB give it a binary
collation, so that two identities that differ only by case stay different:

```sql
aggregate_id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
```

A `CompoundIdentity` returns an array and makes `push` raise `UnsupportedAggregateIdentity`. Give it a text form that is
different for each identity:

```php
<?php

declare(strict_types=1);

use TinyBlocks\BuildingBlocks\Entity\CompoundIdentity;
use TinyBlocks\BuildingBlocks\Entity\CompoundIdentityBehavior;

final readonly class AppointmentId implements CompoundIdentity
{
    use CompoundIdentityBehavior;

    public function __construct(public string $tenantId, public string $practitionerId)
    {
    }

    public function identityValue(): string
    {
        return json_encode([$this->tenantId, $this->practitionerId], JSON_THROW_ON_ERROR);
    }
}

new AppointmentId(tenantId: 'tenant-1', practitionerId: 'pra-42')->identityValue(); # ["tenant-1","pra-42"]
```

#### IdentityColumn

Implement it to convert the identities in another way. `name` returns the name of the column, and `convert` receives the
value of the identity as it is, an array included, and returns the text to store. Pass it to `Columns::from`, which
takes every column. For the identity that you do not change, use the column of the library:

```php
IdentityColumnType::BINARY->toColumn(name: 'id')->name(); # id
```

### Reading the outbox from a relay

The relay decides whether an event is lost, repeated, or published out of order. One that reads the log of the database
(change data capture) receives the rows in the order of the commits, and does not need the queries below.

#### Marking the published rows

Add a column that tells which rows were published. The library ignores the columns that it does not know.

```sql
ALTER TABLE outbox_events
    ADD COLUMN relayed_at TIMESTAMP(6) NULL DEFAULT NULL,
    ADD INDEX idx_outbox_events_relayed_at_created_at_id (relayed_at, created_at, id);
```

On PostgreSQL:

```sql
ALTER TABLE outbox_events ADD COLUMN relayed_at TIMESTAMPTZ(6);
CREATE INDEX idx_outbox_events_pending ON outbox_events (created_at, id) WHERE relayed_at IS NULL;
```

**Do not read with a cursor**, such as `id > :last` or `created_at > :last`. Both values are set before the commit, so a
transaction that commits late leaves a row behind the cursor, and that event is never published.

#### Reading a batch

Each turn of the relay is one transaction. `SKIP LOCKED` lets several relays work without taking the same rows. It needs
MySQL 8.0, MariaDB 10.6, or PostgreSQL.

```sql
SET time_zone = '+00:00';
SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
START TRANSACTION;

SELECT id, payload, revision, event_type, occurred_at, aggregate_id, aggregate_type, aggregate_version
FROM outbox_events
WHERE relayed_at IS NULL
ORDER BY created_at, id
LIMIT 100
FOR UPDATE SKIP LOCKED;

-- Publish the rows, wait for the confirmation of the broker, and then mark them.
UPDATE outbox_events SET relayed_at = CURRENT_TIMESTAMP(6) WHERE id IN (...);

COMMIT;
```

On MySQL and MariaDB keep `READ COMMITTED`, or each `push` waits until the relay commits. On PostgreSQL leave out both
`SET` lines, because that level is the default and a `TIMESTAMPTZ` is read with its offset.

Keep both columns in the `ORDER BY`. On MySQL and MariaDB the rows of one insert have the same `created_at`, and the
`id` gives their order.

#### Choosing what to publish

No column tells a domain event from an integration event. Keep in the relay the list of the `event_type` values to
publish, and mark the other rows as relayed. A relay that publishes every row turns your internal model into a contract.

#### Order and duplicates

A relay that stops before its commit publishes the batch again. Consumers have to ignore an `id` that they already
processed, as the [inbox](#receiving-events) does.

Only the events of one aggregate have an order, given by `aggregate_version`. Several relays can publish them out of
order. Use a single relay, divide the aggregates among the relays by a hash of `aggregate_id`, or make the consumers
check the version.

#### Removing old rows

Delete the rows by `relayed_at`, some time after they were published. The unique constraint protects only the versions
that are still in the table. **Keep the version of the aggregate in its own table.** Computed from this one, it starts
again at 0 when the rows are deleted, and a consumer that checks the version ignores the new events.

### Receiving events

A broker may deliver an event more than once. The inbox registers each event in the same transaction as its effect, and
refuses the ones that are already there.

#### Creating the inbox table

On MySQL and MariaDB:

```sql
CREATE TABLE inbox_events
(
    event_id     BINARY(16)   NOT NULL,
    producer     VARCHAR(64)  NOT NULL,
    event_type   VARCHAR(255) NOT NULL,
    processed_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (event_id, producer),
    INDEX idx_inbox_events_processed_at (processed_at)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_bin;
```

On PostgreSQL:

```sql
CREATE TABLE inbox_events
(
    event_id     UUID           NOT NULL,
    producer     VARCHAR(64)    NOT NULL,
    event_type   VARCHAR(255)   NOT NULL,
    processed_at TIMESTAMPTZ(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (event_id, producer)
);
CREATE INDEX idx_inbox_events_processed_at ON inbox_events (processed_at);
```

* **The primary key is what refuses a repeated event.** Without it, every delivery takes effect.
* A `UUID` column receives text, so set the identifier to `STRING`, as shown in [InboxTableLayout](#inboxtablelayout).
* Two consumers that react to the same event in one database need a table each, or only the first one takes effect.

#### DoctrineInboxRepository

Registers the events through a connection of Doctrine DBAL. Give it the same connection that writes the effect.

| Parameter     | Content                                                                             |
|---------------|-------------------------------------------------------------------------------------|
| `connection`  | The Doctrine DBAL connection.                                                       |
| `tableLayout` | The [names in your table](#inboxtablelayout). Omit it when they are the ones above. |

In your classes, depend on the interface `TinyBlocks\Outbox\InboxRepository`, which declares only `register`.

#### register

Call it before the effect, and let the exception end the transaction. A repeated event needs no more work, so confirm it
to the broker.

```php
<?php

declare(strict_types=1);

use TinyBlocks\Outbox\DoctrineInboxRepository;
use TinyBlocks\Outbox\Exceptions\EventAlreadyProcessed;

$inbox = new DoctrineInboxRepository(connection: $connection);
$eventId = '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e';

try {
    $connection->transactional(static function () use ($inbox, $eventId): void {
        $inbox->register(eventId: $eventId, producer: 'orders', eventType: 'OrderPlaced');
        # Write the effect of the event here, through the same connection.
    });
} catch (EventAlreadyProcessed $exception) {
    $exception->eventId;  # 018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e
    $exception->producer; # orders
}

# Confirm the event to the broker here.
```

When two processes receive the same event at the same time, the second one waits for the transaction of the first. **An
effect outside the database, such as an email, is not undone by a rollback.** Write it to the outbox, and let the relay
send it.

It raises these exceptions of `TinyBlocks\Outbox\Exceptions`:

| Raises                           | When                                                                             |
|----------------------------------|----------------------------------------------------------------------------------|
| `EventAlreadyProcessed`          | The event is already in the table.                                               |
| `InboxRequiresActiveTransaction` | There is no open transaction.                                                    |
| `IdentityIsNotUuid`              | The identifier is not a UUID, and its [column](#identitycolumntype) is `BINARY`. |

#### InboxTableLayout

The names in your table, when they are not the default ones. Each method returns a copy.

```php
<?php

declare(strict_types=1);

use TinyBlocks\Outbox\DoctrineInboxRepository;
use TinyBlocks\Outbox\Schema\IdentityColumnType;
use TinyBlocks\Outbox\Schema\InboxTableLayout;

$tableLayout = InboxTableLayout::default()
    ->withEventId(name: 'message_id', type: IdentityColumnType::STRING)
    ->withTableName(tableName: 'received_messages');

$inbox = new DoctrineInboxRepository(connection: $connection, tableLayout: $tableLayout);
```

| Method          | Default                                         |
|-----------------|-------------------------------------------------|
| `withEventId`   | `event_id`, as [`BINARY`](#identitycolumntype). |
| `withProducer`  | `producer`                                      |
| `withEventType` | `event_type`                                    |
| `withTableName` | `inbox_events`                                  |

Use `STRING` when the producer gives identifiers that are not UUIDs, with a text column such as `VARCHAR(120)`.

#### InMemoryInboxRepository

`TinyBlocks\Outbox\InMemoryInboxRepository` keeps the events in memory, for your tests. It refuses a repeated event, and
requires no transaction.

```php
$inMemory = InMemoryInboxRepository::create();
$inMemory->register(eventId: 'evt_1', producer: 'orders', eventType: 'OrderPlaced');
$inMemory->register(eventId: 'evt_1', producer: 'orders', eventType: 'OrderPlaced'); # EventAlreadyProcessed
```

#### Removing old events

Delete the rows by `processed_at`. Keep them for longer than the broker can take to deliver an event again, because an
event that is no longer in the table takes effect once more.

## FAQ

### 01. What is the difference between revision and aggregate_version?

`revision` is the version of the fields of an event type, and you change it in the class. `aggregate_version` counts the
events of one aggregate, and the aggregate changes it.

### 02. Why is an event without a translator stored too?

Each event of an aggregate takes one version, and the unique constraint protects only the versions that have a row.
Without that row, two processes could write the same version and neither would notice.

### 03. What should I do after a DuplicateAggregateVersion?

Another process changed the aggregate after you loaded it. Roll back, load the aggregate again, and run the command
again on the new state.

### 04. Can I use the outbox with an event-sourced aggregate?

Yes. `push` accepts the records of any aggregate, and `pullEvents` of an `EventSourcingRoot` returns the same type. The
outbox is not an event store: it does not read the events back.

## License

**Outbox** is licensed under [MIT](LICENSE).

## Contributing

Please follow the [contributing guidelines](https://github.com/tiny-blocks/.github/blob/main/CONTRIBUTING.md) to
contribute to the project.
