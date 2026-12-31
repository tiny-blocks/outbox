# Outbox

[![License](https://img.shields.io/badge/license-MIT-green)](https://github.com/tiny-blocks/outbox/blob/main/LICENSE)

* [Overview](#overview)
* [Installation](#installation)
* [How to use](#how-to-use)
    + [DoctrineOutboxRepository](#doctrineoutboxrepository)
    + [OutboxRepository](#outboxrepository)
    + [InMemoryOutboxRepository](#inmemoryoutboxrepository)
    + [PayloadSerializer](#payloadserializer)
    + [PayloadSerializerReflection](#payloadserializerreflection)
    + [PayloadSerializers](#payloadserializers)
    + [SerializedPayload](#serializedpayload)
    + [TableLayout](#tablelayout)
    + [TableLayoutBuilder](#tablelayoutbuilder-1)
    + [UniqueConstraint](#uniqueconstraint)
    + [Columns](#columns)
    + [ColumnsBuilder](#columnsbuilder-1)
    + [IdentityColumnType](#identitycolumntype)
    + [IdentityColumn](#identitycolumn)
    + [DoctrineInboxRepository](#doctrineinboxrepository)
    + [InboxRepository](#inboxrepository)
    + [InMemoryInboxRepository](#inmemoryinboxrepository)
    + [InboxTableLayout](#inboxtablelayout)
* [FAQ](#faq)
* [License](#license)
* [Contributing](#contributing)

## Overview

[Outbox](https://tiny-blocks.github.io/outbox/) implements the Transactional Outbox pattern: it writes the events of an
aggregate to a table of the same database, in the same transaction as the aggregate, through Doctrine DBAL. Saving an
aggregate and publishing its events are otherwise two separate writes, and a failure between them loses one of the two.

It does not publish. A separate process, the relay, reads the table and publishes the events, and you provide it. The
[FAQ](#faq) tells how it reads the table. The aggregates and the events come from
[tiny-blocks/building-blocks](https://github.com/tiny-blocks/building-blocks).

On the side of the consumer, the [inbox](#doctrineinboxrepository) makes an event that arrives twice take effect only
once.

## Installation

```bash
composer require tiny-blocks/outbox
```

## How to use

Create the table of [DoctrineOutboxRepository](#doctrineoutboxrepository), and push the events of the aggregate in the
transaction that saves its state.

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

The short examples below use the same imports, classes, and variables. The repositories are in `TinyBlocks\Outbox`, the
types that describe the tables in `TinyBlocks\Outbox\Schema`, and the types that write the payload in
`TinyBlocks\Outbox\Serialization`.

The exceptions are in `TinyBlocks\Outbox\Exceptions`.

### DoctrineOutboxRepository

Writes the events through a connection of Doctrine DBAL. It is an [OutboxRepository](#outboxrepository), and has the
method `push` of that interface. Give the constructor the same connection that saves the aggregate:

| Parameter     | Content                                                                            |
|---------------|------------------------------------------------------------------------------------|
| `connection`  | The Doctrine DBAL connection.                                                      |
| `serializers` | How the payload of an integration event is written, as [PayloadSerializers](#payloadserializers).       |
| `translators` | Which events become integration events, as explained below. It can be empty.       |
| `tableLayout` | The names in your table, as a [TableLayout](#tablelayout). Omit it when they are the ones below. |

**The table.** The library does not create it. Add it in a migration of your own.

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

On MySQL and MariaDB:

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

**Keep every session in UTC with `SET time_zone = '+00:00'`, the one of the relay too.** In another time zone
`occurred_at` is read hours off, and in one with daylight saving time it can be stored one hour off.

**Keep the default of `occurred_at`.** Without it, a server with `explicit_defaults_for_timestamp = OFF`, the default of
MariaDB before 10.10, overwrites the moment of the event when the relay marks the row.

MySQL needs version 8.0.19 or later. When the connection to MariaDB sets `serverVersion`, write the one of MariaDB, such
as `11.8.2-MariaDB`.

On PostgreSQL:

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

For the `UUID` columns set both identities to `STRING`, as shown in [Columns](#columns). The default `BINARY` fails
there when the connection emulates the prepared statements. To keep it, declare both columns as `BYTEA`.

Keep the default of `created_at`, because the relay reads the rows in that order. `CURRENT_TIMESTAMP` would be the start
of the transaction.

`JSONB` refuses the null character (`\u0000`) and does not keep the order of the keys. Use `JSON` when that matters.

**The integration events.** A translator turns a domain event, which is internal to your model, into an integration
event, which is the contract that other systems read. The row then takes the type, the revision, and the payload of the
integration event. The first translator that supports the record is used.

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
then tell the two forms apart, and convert the old one with an
[upcaster of building-blocks](https://github.com/tiny-blocks/building-blocks#upcaster).

An event without a translator is stored as the domain event itself, with its own type, its own revision, and the payload
of [SerializedPayload::fromEvent](#serializedpayloadfromevent). It is stored for the unique constraint to work, and it
is not a contract, so do not let the relay publish it.

#### DoctrineOutboxRepository::preservingMicroseconds

Returns a copy that writes the native dates, and the `Instant` and the `Period` of `tiny-blocks/time`, with
microseconds, such as `2026-02-13T08:49:44.931408+00:00`. It applies to the events without a translator. For the
integration events, use
[PayloadSerializerReflection::preservingMicroseconds](#payloadserializerreflectionpreservingmicroseconds).

```php
$precise = $outbox->preservingMicroseconds();
```

Before you use it, check that the consumers read a date with a fraction of a second. The column `occurred_at` always has
the microseconds.

### OutboxRepository

The interface that writes the events. Depend on it in your classes, and give them a
[DoctrineOutboxRepository](#doctrineoutboxrepository), or an [InMemoryOutboxRepository](#inmemoryoutboxrepository) in
the tests.

#### OutboxRepository::push

Writes one row for each event, in the order of the records. Consecutive events of one aggregate share an insert of up to
100 rows and 1 MiB of payload.

```php
$order = Order::place(id: new OrderId(value: UuidV7::generate()), item: 'pen');
$connection->transactional(static fn() => $outbox->push(records: $order->pullEvents()));
```

The library opens no transaction, because the events must be committed or lost together with the state of the aggregate.
It also does not retry.

Roll back when `push` throws. Then load the aggregate again before a new attempt, because `pullEvents` already emptied
it.

| Raises                            | When                                                                                    |
|-----------------------------------|-----------------------------------------------------------------------------------------|
| `OutboxRequiresActiveTransaction` | There is no open transaction.                                                           |
| `DuplicateAggregateVersion`       | Another process already wrote this version of the aggregate.                            |
| `DuplicateOutboxEvent`            | An event with the same `id` is already in the table.                                    |
| `InvalidPayloadJson`              | The payload is not valid JSON, or cannot be encoded.                                    |
| `IdentityIsNotUuid`               | The identity is not a UUID, and the type of its column is `BINARY`.                     |
| `PayloadSerializerNotConfigured`  | No [PayloadSerializer](#payloadserializer) supports the integration event.                                  |
| `InvalidEventType`                | The class name of the integration event is not a valid event type.                      |
| `UnsupportedAggregateIdentity`    | The value of the identity does not fit in one column, as [IdentityColumnType](#identitycolumntype) explains. |

`InvalidEventType` is in `TinyBlocks\BuildingBlocks\Exceptions`. Other database errors, such as a deadlock or a lost
connection, are the exceptions of Doctrine DBAL. To retry after one of them, run the whole transaction again, from the
loading of the aggregate.

**The two duplicate exceptions name the events of the refused insert, and not the repeated one.** With several events,
the message has the first and the last version, or the first and the last `id`. The previous exception has the message
of the database, which may cut the repeated value short. `DuplicateAggregateVersion` also has the properties
`aggregateId`, `aggregateType`, and `aggregateVersion`, which is the first version.

### InMemoryOutboxRepository

An [OutboxRepository](#outboxrepository) that keeps the records in memory, for your tests. It requires no transaction,
accepts a repeated version, and neither translates nor serializes. Test on a database what reaches the table.

#### InMemoryOutboxRepository::create

Creates a repository without records.

```php
InMemoryOutboxRepository::create()->records()->count(); # 0
```

#### InMemoryOutboxRepository::records

Returns the records of every `push`, in the order they were received.

```php
$inMemory = InMemoryOutboxRepository::create();
$inMemory->push(records: Order::place(id: new OrderId(value: UuidV7::generate()), item: 'ink')->pullEvents());
$inMemory->records()->count(); # 1
```

### PayloadSerializer

The interface that decides how the payload of an integration event is written.
[PayloadSerializerReflection](#payloadserializerreflection) serves most cases. Implement it when an event needs another
shape. The record gives the event and its `aggregateId`, `aggregateType`, `aggregateVersion`, and `occurredAt`.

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

#### PayloadSerializer::supports

Returns whether the serializer handles a record.

```php
$placed = Order::place(id: new OrderId(value: UuidV7::generate()), item: 'book')->peekEvents()->first();
$received = IntegrationEventRecord::from(eventRecord: $placed, integrationEvent: new PurchaseReceived(product: 'book'));
new PurchaseReceivedSerializer()->supports(record: $received); # true
```

#### PayloadSerializer::serialize

Returns the payload of a record, as a [SerializedPayload](#serializedpayload). It is called only for a record that
`supports` accepted.

```php
new PurchaseReceivedSerializer()->serialize(record: $received)->toJson(); # {"product":{"name":"book"},"position":1}
```

### PayloadSerializerReflection

A [PayloadSerializer](#payloadserializer) that supports every integration event. It writes the properties of the event,
by the rules of [SerializedPayload::fromEvent](#serializedpayloadfromevent). Each of the methods below returns a copy.

#### PayloadSerializerReflection::withMapper

Uses your [mapper](https://github.com/tiny-blocks/mapper), which gives the names of the fields and the form of the
values inside the event. The event itself is always an object. The serializer below writes `packageId` as `package_id`,
and no `null`:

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

#### PayloadSerializerReflection::omittingNulls

Leaves out the properties that are `null`, the ones of the objects inside the event too.

```php
$serializer = new PayloadSerializerReflection()->omittingNulls();
```

#### PayloadSerializerReflection::preservingMicroseconds

Writes the dates of the integration events with microseconds, as
[DoctrineOutboxRepository::preservingMicroseconds](#doctrineoutboxrepositorypreservingmicroseconds) does for the other
events.

```php
$serializers = PayloadSerializers::createFrom(elements: [new PayloadSerializerReflection()->preservingMicroseconds()]);
```

### PayloadSerializers

A [collection](https://github.com/tiny-blocks/collection) of serializers. It has the methods of `Collection` too.

The first serializer that supports the record is used. `PayloadSerializerReflection` supports every event, so it comes
last. Events without a translator never reach the serializers.

#### PayloadSerializers::findFor

Returns the first serializer that supports the record, or `null` when there is none. The repository calls it for you.

```php
$serializers->findFor(record: $received) instanceof PayloadSerializerReflection; # true
PayloadSerializers::createFromEmpty()->findFor(record: $received);               # null
```

### SerializedPayload

The JSON text that a serializer returns.

Every method that creates one raises `InvalidPayloadJson` when the text is not valid JSON, or when the data cannot be
encoded. The message tells the reason and never the content, which can hold personal data.

#### SerializedPayload::fromEvent

Creates the payload from the properties of an object. It is a JSON object with **every property that has a value, the
private and protected ones included**. It is `{}` for an event without properties.

Mark with `TinyBlocks\Mapper\Transient` a property that must not be stored, such as personal data or a secret. It is
`document` in this example:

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
$payload = SerializedPayload::fromEvent(event: $event);

$payload->toJson(); # {"plan":"annual","customerId":"cus-1","registeredAt":"2026-02-13T08:49:44+00:00"}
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

To write a list after elements were removed from a collection, put its `discardingKeys()` in the event.

#### SerializedPayload::fromArray

Creates the payload from an array, which is encoded. An empty array is written as `{}`.

```php
SerializedPayload::fromArray(payload: ['product' => 'book'])->toJson(); # {"product":"book"}
SerializedPayload::fromArray(payload: [])->toJson();                    # {}
```

#### SerializedPayload::from

Creates the payload from JSON text that is ready.

```php
SerializedPayload::from(payload: '{"product":"book"}')->toJson(); # {"product":"book"}
```

#### SerializedPayload::toJson

Returns the JSON text.

```php
SerializedPayload::fromEvent(event: new OrderPlaced(item: 'ink'))->toJson(); # {"item":"ink"}
```

### TableLayout

The names in your table. Pass one as the `tableLayout` of [DoctrineOutboxRepository](#doctrineoutboxrepository) when
they differ from the default ones.

```php
<?php

declare(strict_types=1);

use TinyBlocks\Outbox\Schema\TableLayout;

$tableLayout = TableLayout::builder()
    ->withTableName(tableName: 'order_events')
    ->withUniqueConstraint(name: 'unq_order_events_version')
    ->build();

$tableLayout->tableName; # order_events
```

#### TableLayout::builder

Creates a [TableLayoutBuilder](#tablelayoutbuilder-1) with the default names. What you do not change keeps its default.

```php
$tableLayout = TableLayout::builder()->withTableName(tableName: 'order_events')->build();
$tableLayout->uniqueConstraint->name; # unq_outbox_events_aggregate_type_aggregate_id_aggregate_version
```

#### TableLayout::default

Creates the layout with the default names, the one that the repository uses when you give none.

```php
TableLayout::default()->tableName; # outbox_events
```

#### TableLayout::from

Creates a layout from its three parts: the `columns`, the `tableName`, and the `uniqueConstraint`.

```php
$constraint = UniqueConstraint::named(name: 'unq_order_events_version');
TableLayout::from(columns: Columns::default(), tableName: 'order_events', uniqueConstraint: $constraint);
```

### TableLayoutBuilder

Builds a [TableLayout](#tablelayout). The methods change the builder and return it, so start a new builder for each
layout.

#### TableLayoutBuilder::create

Creates a builder with the default names, as [TableLayout::builder](#tablelayoutbuilder) does.

```php
TableLayoutBuilder::create()->build()->columns->payload; # payload
```

#### TableLayoutBuilder::withColumns

Sets the [Columns](#columns). The default is the columns with their default names.

```php
$columns = Columns::builder()->withPayload(name: 'body')->build();
TableLayout::builder()->withColumns(columns: $columns)->build()->columns->payload; # body
```

#### TableLayoutBuilder::withTableName

Sets the name of the table. The default is `outbox_events`. It can have the schema too.

```php
TableLayout::builder()->withTableName(tableName: 'billing.outbox_events')->build()->tableName; # billing.outbox_events
```

#### TableLayoutBuilder::withUniqueConstraint

Sets the name of the unique constraint. The default is
`unq_outbox_events_aggregate_type_aggregate_id_aggregate_version`.

```php
$tableLayout = TableLayout::builder()->withUniqueConstraint(name: 'unq_order_events_version')->build();
$tableLayout->uniqueConstraint->name; # unq_order_events_version
```

It must be the name in the database, or a `DuplicateAggregateVersion` is reported as a `DuplicateOutboxEvent`.
PostgreSQL cuts names at 63 characters. SQLite never reports the name, so there it is always a `DuplicateOutboxEvent`.

#### TableLayoutBuilder::build

Returns the layout.

```php
$builder = TableLayout::builder();
$builder->withTableName(tableName: 'order_events') === $builder; # true
$builder->build()->tableName;                                    # order_events
```

### UniqueConstraint

The constraint that allows one event for each version of an aggregate. The property `name` has its name.

#### UniqueConstraint::named

Creates a constraint with the name that it has in the database.

```php
UniqueConstraint::named(name: 'unq_order_events_version')->name; # unq_order_events_version
```

#### UniqueConstraint::default

Creates the constraint with the default name.

```php
UniqueConstraint::default()->name; # unq_outbox_events_aggregate_type_aggregate_id_aggregate_version
```

#### UniqueConstraint::isViolatedBy

Tells whether the message of a `UniqueConstraintViolationException` of Doctrine DBAL has the name of this constraint.
The repository uses it to choose between the two duplicate exceptions. Here `$exception` is the
`DuplicateAggregateVersion` that a `push` raised.

```php
$violation = $exception->getPrevious();
UniqueConstraint::default()->isViolatedBy(exception: $violation);                               # true
UniqueConstraint::named(name: 'unq_order_events_version')->isViolatedBy(exception: $violation); # false
```

### Columns

The names of the columns, and how the two identities are stored. This one is for the `UUID` columns of PostgreSQL, with
another name for the type:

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

$tableLayout->columns->eventType; # kind
```

#### Columns::builder

Creates a [ColumnsBuilder](#columnsbuilder-1) with the default names. What you do not change keeps its default.

```php
$columns = Columns::builder()->withPayload(name: 'body')->build();
$columns->payload;  # body
$columns->revision; # revision
```

#### Columns::default

Creates the columns with the default names.

```php
Columns::default()->eventType; # event_type
```

#### Columns::from

Creates the columns from all of their names. Use it to give an [IdentityColumn](#identitycolumn) of your own.

```php
$columns = Columns::from(
    id: IdentityColumnType::BINARY->toColumn(name: 'id'),
    payload: 'body',
    revision: 'revision',
    createdAt: 'created_at',
    eventType: 'kind',
    occurredAt: 'occurred_at',
    aggregateId: IdentityColumnType::STRING->toColumn(name: 'order_number'),
    aggregateType: 'aggregate_type',
    aggregateVersion: 'aggregate_version'
);
$columns->aggregateId->name(); # order_number
```

### ColumnsBuilder

Builds the [Columns](#columns). The methods change the builder and return it, so start a new builder for each set of
columns.

#### ColumnsBuilder::create

Creates a builder with the default names, as [Columns::builder](#columnsbuilder) does.

```php
ColumnsBuilder::create()->build()->aggregateId->name(); # aggregate_id
```

#### ColumnsBuilder::withId

Sets the name of the column of the event identifier, and its [IdentityColumnType](#identitycolumntype). The default is
`id`, as `BINARY`.

```php
$columns = Columns::builder()->withId(name: 'event_id', type: IdentityColumnType::BINARY)->build();
strlen($columns->id->convert(identityValue: '018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e')); # 16
```

#### ColumnsBuilder::withPayload

Sets the name of the column of the payload. The default is `payload`.

```php
Columns::builder()->withPayload(name: 'body')->build()->payload; # body
```

#### ColumnsBuilder::withRevision

Sets the name of the column of the revision. The default is `revision`.

```php
Columns::builder()->withRevision(name: 'event_revision')->build()->revision; # event_revision
```

#### ColumnsBuilder::withEventType

Sets the name of the column of the event type. The default is `event_type`.

```php
Columns::builder()->withEventType(name: 'kind')->build()->eventType; # kind
```

#### ColumnsBuilder::withOccurredAt

Sets the name of the column of the moment of the event. The default is `occurred_at`.

```php
Columns::builder()->withOccurredAt(name: 'happened_at')->build()->occurredAt; # happened_at
```

#### ColumnsBuilder::withAggregateId

Sets the name of the column of the aggregate identity, and its [IdentityColumnType](#identitycolumntype). The default is
`aggregate_id`, as `BINARY`.

```php
$columns = Columns::builder()->withAggregateId(name: 'order_number', type: IdentityColumnType::STRING)->build();
$columns->aggregateId->convert(identityValue: 1042); # 1042
```

#### ColumnsBuilder::withAggregateType

Sets the name of the column of the aggregate type. The default is `aggregate_type`. Every name is written in the
statement as it is, so quote one that is a reserved word of the database.

```php
Columns::builder()->withAggregateType(name: '`group`')->build()->aggregateType; # `group`
```

#### ColumnsBuilder::withAggregateVersion

Sets the name of the column of the aggregate version. The default is `aggregate_version`.

```php
Columns::builder()->withAggregateVersion(name: 'position')->build()->aggregateVersion; # position
```

#### ColumnsBuilder::withCreatedAt

Sets the name of the column of the insertion moment. The default is `created_at`. It does not change what `push` writes,
because the database fills that column. It only gives the name to code of yours that reads `$columns->createdAt`, such
as a migration.

```php
Columns::builder()->withCreatedAt(name: 'inserted_at')->build()->createdAt; # inserted_at
```

#### ColumnsBuilder::build

Returns the columns.

```php
$builder = Columns::builder()->withPayload(name: 'body')->withEventType(name: 'kind');
$builder->build()->eventType;            # kind
$builder->build() == Columns::default(); # false
```

### IdentityColumnType

An enum with the forms in which an identity is stored.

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

#### IdentityColumnType::toColumn

Creates the [IdentityColumn](#identitycolumn) of the library for this form, with a name.

```php
IdentityColumnType::BINARY->toColumn(name: 'id')->name(); # id
```

### IdentityColumn

The interface of a column that stores an identity. Implement it to convert the identities in another way, and pass it to
[Columns::from](#columnsfrom), which takes every column. For the identity that you do not change, use
[IdentityColumnType::toColumn](#identitycolumntypetocolumn). This one stores a compound identity as JSON:

```php
<?php

declare(strict_types=1);

use TinyBlocks\Outbox\Schema\Columns;
use TinyBlocks\Outbox\Schema\IdentityColumn;
use TinyBlocks\Outbox\Schema\IdentityColumnType;

final readonly class JsonIdentityColumn implements IdentityColumn
{
    public function __construct(private string $name)
    {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function convert(mixed $identityValue): string
    {
        return json_encode($identityValue, JSON_THROW_ON_ERROR);
    }
}

$columns = Columns::from(
    id: IdentityColumnType::BINARY->toColumn(name: 'id'),
    payload: 'payload',
    revision: 'revision',
    createdAt: 'created_at',
    eventType: 'event_type',
    occurredAt: 'occurred_at',
    aggregateId: new JsonIdentityColumn(name: 'aggregate_id'),
    aggregateType: 'aggregate_type',
    aggregateVersion: 'aggregate_version'
);

$columns->aggregateId->convert(identityValue: ['tenantId' => 'tenant-1']); # {"tenantId":"tenant-1"}
```

#### IdentityColumn::name

Returns the name of the column.

```php
new JsonIdentityColumn(name: 'aggregate_id')->name(); # aggregate_id
```

#### IdentityColumn::convert

Returns the text to store. It receives the value of the identity as it is, an array included.

```php
new JsonIdentityColumn(name: 'aggregate_id')->convert(identityValue: ['tenant-1', 42]); # ["tenant-1",42]
```

### DoctrineInboxRepository

Registers the received events through a connection of Doctrine DBAL. A broker may deliver an event more than once. The
inbox registers each event in the same transaction as its effect, and refuses the ones that are already there. It is an
[InboxRepository](#inboxrepository), and has the method `register` of that interface.

Give the constructor the same connection that writes the effect:

| Parameter     | Content                                                                                  |
|---------------|------------------------------------------------------------------------------------------|
| `connection`  | The Doctrine DBAL connection.                                                            |
| `tableLayout` | The names in your table, as an [InboxTableLayout](#inboxtablelayout). Omit it when they are the ones below. |

The library does not create the table. On MySQL and MariaDB:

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

**The primary key is what refuses a repeated event.** Without it, every delivery takes effect.

For the `UUID` column set the identifier to `STRING`, as shown in [InboxTableLayout](#inboxtablelayout). The default
`BINARY` fails there when the connection emulates the prepared statements.

Two consumers that react to the same event in one database need a table each, or only the first one takes effect.

Delete the old rows by `processed_at`. Keep them for longer than the broker can take to deliver an event again, because
an event that is no longer in the table takes effect once more.

### InboxRepository

The interface that registers the received events. Depend on it in your classes, and give them a
[DoctrineInboxRepository](#doctrineinboxrepository), or an [InMemoryInboxRepository](#inmemoryinboxrepository) in the
tests.

#### InboxRepository::register

Registers an event as processed. Call it before the effect, and let the exception end the transaction. A repeated event
needs no more work, so confirm it to the broker.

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
    # The event was processed before. $exception->eventId and $exception->producer tell which one it is.
}

# Confirm the event to the broker here.
```

When two processes receive the same event at the same time, the second one waits for the transaction of the first. **An
effect outside the database, such as an email, is not undone by a rollback.** Write it to the outbox, and let the relay
send it.

| Raises                           | When                                                                  |
|----------------------------------|-----------------------------------------------------------------------|
| `EventAlreadyProcessed`          | The event is already in the table.                                    |
| `InboxRequiresActiveTransaction` | There is no open transaction.                                         |
| `IdentityIsNotUuid`              | The identifier is not a UUID, and the type of its column is `BINARY`. |

### InMemoryInboxRepository

An [InboxRepository](#inboxrepository) that keeps the events in memory, for your tests. It refuses a repeated event,
requires no transaction, and accepts any text as the identifier. An event stays registered when its effect fails.

#### InMemoryInboxRepository::create

Creates a repository without events.

```php
$inMemory = InMemoryInboxRepository::create();
$inMemory->register(eventId: 'evt_1', producer: 'orders', eventType: 'OrderPlaced');
```

The same `register` again raises `EventAlreadyProcessed`.

### InboxTableLayout

The names in the table of the inbox, when they are not the default ones. Each method that starts with `with` returns a
copy.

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

#### InboxTableLayout::default

Creates the layout with the default names.

```php
InboxTableLayout::default()->tableName; # inbox_events
```

#### InboxTableLayout::withEventId

Sets the name of the column of the event identifier, and its [IdentityColumnType](#identitycolumntype). The default is
`event_id`, as `BINARY`.

```php
$tableLayout = InboxTableLayout::default()->withEventId(name: 'message_id', type: IdentityColumnType::STRING);
$tableLayout->eventId->convert(identityValue: 'evt_1PqL'); # evt_1PqL
```

Use `STRING` when the producer gives identifiers that are not UUIDs, with a text column such as `VARCHAR(120)`.

#### InboxTableLayout::withProducer

Sets the name of the column of the producer. The default is `producer`.

```php
$tableLayout = InboxTableLayout::default();
$tableLayout->withProducer(name: 'source')->producer; # source
$tableLayout->producer;                               # producer
```

#### InboxTableLayout::withEventType

Sets the name of the column of the event type. The default is `event_type`.

```php
InboxTableLayout::default()->withEventType(name: 'message_type')->eventType; # message_type
```

#### InboxTableLayout::withTableName

Sets the name of the table. The default is `inbox_events`.

```php
InboxTableLayout::default()->withTableName(tableName: 'billing_inbox_events')->tableName; # billing_inbox_events
```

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

### 05. How does a relay read the outbox?

The relay decides whether an event is lost, repeated, or published out of order. One that reads the log of the database
(change data capture) receives the rows in the order of the commits, and does not need the queries below.

First, add a column that tells which rows were published. The library ignores the columns that it does not know. On
MySQL and MariaDB:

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

On MySQL, while most of the rows are pending, that query can lock all of them, and a second relay receives none. When
you run several relays, write `FROM outbox_events FORCE INDEX (idx_outbox_events_relayed_at_created_at_id)`.

Keep both columns in the `ORDER BY`. On MySQL and MariaDB the rows of one insert have the same `created_at`, and the
`id` gives their order.

### 06. Which rows should the relay publish?

Only the integration events. No column tells them from the domain events, so keep in the relay the list of the
`event_type` values to publish, and mark the other rows as relayed. A relay that publishes every row turns your internal
model into a contract.

### 07. Can an event be published twice, or out of order?

Yes. A relay that stops before its commit publishes the batch again. Consumers have to ignore an `id` that they already
processed, as [InboxRepository::register](#inboxrepositoryregister) does.

Only the events of one aggregate have an order, given by `aggregate_version`. Several relays can publish them out of
order. Use a single relay, divide the aggregates among the relays by a hash of `aggregate_id`, or make the consumers
check the version.

### 08. When can the old rows of the outbox be deleted?

Some time after they were published, by `relayed_at`. The unique constraint protects only the versions that are still in
the table. **Keep the version of the aggregate in its own table.** Computed from this one, it starts again at 0 when the
rows are deleted, and a consumer that checks the version ignores the new events.

## License

**Outbox** is licensed under [MIT](LICENSE).

## Contributing

Please follow the [contributing guidelines](https://github.com/tiny-blocks/.github/blob/main/CONTRIBUTING.md) to
contribute to the project.
