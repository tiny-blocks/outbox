# Outbox

[![License](https://img.shields.io/badge/license-MIT-green)](https://github.com/tiny-blocks/outbox/blob/main/LICENSE)

* [Overview](#overview)
* [Installation](#installation)
* [How to use](#how-to-use)
    + [Expected table schema](#expected-table-schema)
        - [MySQL and MariaDB](#mysql-and-mariadb)
        - [PostgreSQL](#postgresql)
        - [Aggregate identities](#aggregate-identities)
    + [Wiring the repository](#wiring-the-repository)
    + [Producing events from an aggregate](#producing-events-from-an-aggregate)
    + [Declaring integration events and translators](#declaring-integration-events-and-translators)
        - [Declaring an integration event](#declaring-an-integration-event)
        - [Writing a translator](#writing-a-translator)
        - [Registering translators](#registering-translators)
        - [Domain events without translators](#domain-events-without-translators)
    + [Default payload](#default-payload)
        - [Hiding a property](#hiding-a-property)
        - [Keeping the microseconds of dates](#keeping-the-microseconds-of-dates)
    + [Customizing the table layout](#customizing-the-table-layout)
    + [Writing a custom payload serializer](#writing-a-custom-payload-serializer)
    + [Event schema versioning](#event-schema-versioning)
    + [Reading the outbox from a relay](#reading-the-outbox-from-a-relay)
        - [Polling the rows not relayed yet](#polling-the-rows-not-relayed-yet)
        - [Choosing what leaves the bounded context](#choosing-what-leaves-the-bounded-context)
        - [Order and duplicates](#order-and-duplicates)
        - [Removing old rows](#removing-old-rows)
* [FAQ](#faq)
* [License](#license)
* [Contributing](#contributing)

## Overview

The **Transactional Outbox** pattern solves the dual-write problem: persisting an aggregate state change and publishing
an integration event must happen atomically. Doing both independently risks a crash leaving one side committed and the
other lost. The outbox pattern records both in the same database transaction, delegating event delivery to a separate
relay process.

This library is the write-side adapter. It persists every domain fact atomically with aggregate state via Doctrine
DBAL. Domain events with a registered translator follow the pipeline
`DomainEvent → IntegrationEventTranslator → IntegrationEvent → PayloadSerializer → INSERT` and are persisted as
integration events. Domain events without a translator are persisted as well, carrying the domain event itself: the
row takes the domain event's own type and revision, and its payload is produced by reflection over the properties the
event declares. Every record produces a row, so the unique constraint over `(aggregate_type, aggregate_id,
aggregate_version)` can detect lost updates on every state transition.

The library is opinionated on correctness: transactions are always required, JSON validity is always checked, and every
schema decision is left to you: table name, column names, and identity column storage type are all configurable.

The library composes with [`tiny-blocks/building-blocks`](https://github.com/tiny-blocks/building-blocks), which
contributes `DomainEvent`, `EventRecord`, `EventRecords`, `IntegrationEvent`, `IntegrationEventBehavior`,
`IntegrationEventRecord`, `IntegrationEventTranslator`, `IntegrationEventTranslators`, `EventType`, `Revision`,
`AggregateVersion`, and the `EventualAggregateRoot` family. This library provides the persistence step only.

## Installation

```
composer require tiny-blocks/outbox
```

## How to use

### Expected table schema

The library does not create or manage the outbox table. Add it in your own migration. The tests of the library cover
MySQL 8.4 and MariaDB 11.8, and PostgreSQL 17 was verified with the `pdo_pgsql` and `pgsql` drivers.

#### MySQL and MariaDB

The default layout stores the identities in `BINARY(16)` columns, recommended for UUID-based aggregates:

```sql
CREATE TABLE outbox_events
(
    id                BINARY(16)   NOT NULL COMMENT 'The event identifier in UUID format (v7 by default, e.g. 018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e).',
    payload           JSON         NOT NULL COMMENT 'The event payload serialized as a JSON object (e.g. {"transaction_id":"..."}).',
    revision          INT          NOT NULL COMMENT 'The positive integer indicating the schema revision of the persisted event payload (e.g. 1).',
    event_type        VARCHAR(255) NOT NULL COMMENT 'The event type in CamelCase (e.g. PaymentConfirmed). Carries the integration event type when a translator matches, otherwise the domain event type.',
    occurred_at       TIMESTAMP(6) NOT NULL COMMENT 'The UTC date and time when the event occurred in ISO 8601 format (e.g. 2026-02-13T08:49:44.931408+00:00).',
    aggregate_id      BINARY(16)   NOT NULL COMMENT 'The aggregate root identifier in UUID format (e.g. 018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e).',
    aggregate_type    VARCHAR(255) NOT NULL COMMENT 'The aggregate root class name that produced the event in CamelCase (e.g. Transaction).',
    aggregate_version BIGINT       NOT NULL COMMENT 'The version of the aggregate at the moment the event was emitted, used to detect duplicate or out-of-order events per aggregate (e.g. 1).',
    created_at        TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) COMMENT 'The UTC date and time when the record was inserted in ISO 8601 format (e.g. 2026-02-13T08:49:44.931408+00:00).',
    PRIMARY KEY (id),
    CONSTRAINT unq_outbox_events_aggregate_type_aggregate_id_aggregate_version UNIQUE (aggregate_type, aggregate_id, aggregate_version)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci COMMENT ='Table used to persist append-only outbox events for atomic event publication.';
```

MySQL needs version 8.0.19 or later, the first that reads a date with an offset.

MariaDB does not read the offset, so the library converts the date in the statement to the time zone of the session:

* Keep the sessions in UTC (`SET time_zone = '+00:00'`). In a time zone with daylight saving time, one hour of each year
  happens twice, and `occurred_at` can be one hour off when it falls in that hour.
* When the connection sets `serverVersion`, write the one of MariaDB (for example `11.8.2-MariaDB`), because Doctrine
  tells the two databases apart by it.
* A version that does not know the collation `utf8mb4_0900_ai_ci` needs another one, such as `utf8mb4_unicode_ci`.

The library writes to `id`, `aggregate_id`, `aggregate_type`, `event_type`, `revision`, `aggregate_version`, `payload`,
and `occurred_at`. It never writes to `created_at`. The database fills it automatically.

`occurred_at` is copied from the record's `occurredAt`, which `tiny-blocks/building-blocks` resolves from the explicit
argument to `EventRecord::from()`, then the event's own `occurredAt()`, then the current moment. The outbox never reads
the clock itself. The value is written with microsecond precision (e.g. `2026-02-13T08:49:44.931408+00:00`), so a
`TIMESTAMP(6)` column keeps the fractional second. Up to 6.x the value was cut to the second, because
`tiny-blocks/building-blocks` 6.x truncated it. 7.0 requires building-blocks 7.0, which keeps the microseconds.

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
    created_at        TIMESTAMPTZ(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT unq_outbox_events_aggregate_type_aggregate_id_aggregate_version UNIQUE (aggregate_type, aggregate_id, aggregate_version)
);
```

A `UUID` column receives the identifier as text, so configure both identities with `IdentityColumnType::STRING`:

```php
<?php

declare(strict_types=1);

use TinyBlocks\Outbox\Schema\Columns;
use TinyBlocks\Outbox\Schema\IdentityColumnType;
use TinyBlocks\Outbox\Schema\TableLayout;

$tableLayout = TableLayout::builder()
    ->withColumns(columns: Columns::builder()
        ->withId(name: 'id', type: IdentityColumnType::STRING)
        ->withAggregateId(name: 'aggregate_id', type: IdentityColumnType::STRING)
        ->build())
    ->build();
```

The default `IdentityColumnType::BINARY` works as well, with `BYTEA` in place of `UUID` in both columns. Other notes:

* `JSONB` does not keep the order of the keys, and it refuses a text with the null character (`\u0000`). Use `JSON` when
  the consumers depend on the exact text or the events can carry that character.
* PostgreSQL cuts the name of a constraint at 63 characters, and the default name has exactly 63. Keep a custom name
  within that limit, or the library does not recognize the violation.
* After a failed statement PostgreSQL refuses everything until the end of the transaction. Roll back when `push()`
  throws.

#### Aggregate identities

The value that `identityValue()` returns has to fit in one column. It can be a scalar, a `Stringable`, or a
`TinyBlocks\BuildingBlocks\Uuid`. With `IdentityColumnType::BINARY` it also has to be a UUID. For other identities use a
text column and `IdentityColumnType::STRING` (see [Customizing the table layout](#customizing-the-table-layout)). On
MySQL and MariaDB declare it as below, so that two identities that differ only by case stay different:

```sql
aggregate_id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
```

Any other value raises `UnsupportedAggregateIdentity`, which names the aggregate type. That includes a
`CompoundIdentity`, whose value is an array. To store one, give it a text form that cannot be the same for two
identities:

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
```

An `IdentityColumn` of your own, passed to `Columns::from()`, is not limited to those values. It receives the value as
it is, the array of a compound identity included, and returns the text to store.

### Wiring the repository

`DoctrineOutboxRepository` requires a Doctrine DBAL `Connection`, a `PayloadSerializers` collection, and an
`IntegrationEventTranslators` collection. The table layout defaults to table `outbox_events` with BINARY(16) identity
columns.

```php
<?php

declare(strict_types=1);

use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslators;
use TinyBlocks\Outbox\DoctrineOutboxRepository;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;

$repository = new DoctrineOutboxRepository(
    connection: $connection,
    serializers: PayloadSerializers::createFrom(elements: [
        new PayloadSerializerReflection()
    ]),
    translators: IntegrationEventTranslators::createFrom(elements: [
        new OrderPlacedTranslator()
    ])
);
```

`PayloadSerializerReflection` serializes any integration event through
[`tiny-blocks/mapper`](https://github.com/tiny-blocks/mapper), in the shape described in
[Default payload](#default-payload). Register specific serializers before it for integration events that need custom
shaping (see [Writing a custom payload serializer](#writing-a-custom-payload-serializer)).

| Parameter     | Type                          | Required | Description                                                                                                                                                          |
|---------------|-------------------------------|:--------:|----------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `connection`  | `Connection`                  |   Yes    | Doctrine DBAL connection used for all INSERT statements.                                                                                                             |
| `serializers` | `PayloadSerializers`          |   Yes    | Ordered collection of payload serializers operating on integration event records, first match wins.                                                                  |
| `translators` | `IntegrationEventTranslators` |   Yes    | Ordered collection of translators mapping domain events to integration events. Records without a matching translator are persisted carrying the domain event itself. |
| `tableLayout` | `TableLayout`                 |    No    | Table and column configuration, defaults to `outbox_events` with BINARY(16) ids.                                                                                     |

### Producing events from an aggregate

Aggregates that implement `EventualAggregateRoot` and use `EventualAggregateRootBehavior` record domain events in an
internal buffer as state changes occur. The application layer drains that buffer into the outbox inside the same
database transaction that persists the aggregate state. The library filters and translates each domain event
internally: you never pass integration events directly.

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
use TinyBlocks\BuildingBlocks\Uuid;
use TinyBlocks\Outbox\DoctrineOutboxRepository;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;

final readonly class OrderId implements SingleIdentity
{
    use SingleIdentityBehavior;

    public function __construct(public Uuid $value)
    {
    }
}

# A domain event. Stays internal to the bounded context. A translator maps it to the public contract.
final readonly class OrderPlaced implements DomainEvent
{
    use DomainEventBehavior;

    public function __construct(public string $orderId)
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

    private function __construct(private readonly OrderId $id)
    {
    }

    public static function place(OrderId $id): Order
    {
        $order = new Order(id: $id);
        $order->pushEvent(event: new OrderPlaced(orderId: $id->value->toString()));

        return $order;
    }
}

$connection = DriverManager::getConnection(params: [
    'host'     => 'localhost',
    'user'     => 'app',
    'driver'   => 'pdo_mysql',
    'dbname'   => 'app',
    'password' => 'app'
]);

$outboxRepository = new DoctrineOutboxRepository(
    connection: $connection,
    serializers: PayloadSerializers::createFrom(elements: [new PayloadSerializerReflection()]),
    translators: IntegrationEventTranslators::createFromEmpty()
);

# Both the aggregate state change and the outbox write happen inside the same transaction.
$connection->beginTransaction();

try {
    $order = Order::place(id: new OrderId(value: Uuid::generateV7()));

    # Save the state of the order here, through the same connection.

    $outboxRepository->push(records: $order->pullEvents());
    $connection->commit();
} catch (Throwable $exception) {
    $connection->rollBack();
    throw $exception;
}
```

The row has `event_type` `OrderPlaced` and a payload such as `{"orderId":"018f8e94-1c2a-7c3d-9b4e-5f6a7b8c9d0e"}`.

`pullEvents()` returns the recorded events and clears the buffer, so a second `push()` of the same instance does not
send them again. `peekEvents()` returns a copy and keeps the buffer: pushing that copy twice throws
`DuplicateOutboxEvent`. When the transaction is rolled back, the events already pulled are gone from the instance, so
load the aggregate again and repeat the whole unit of work.

### Declaring integration events and translators

#### Declaring an integration event

An integration event is the stable public contract that flows across bounded contexts. Declare it with
`IntegrationEventBehavior`, which provides a default `revision()` returning revision 1. Override `revision()` only
when the event's payload structure changes in a backward-incompatible way.

```php
<?php

declare(strict_types=1);

use TinyBlocks\BuildingBlocks\Event\IntegrationEvent;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventBehavior;
use TinyBlocks\BuildingBlocks\Event\Revision;

# Integration event class names use ubiquitous-language terms, not a suffix like IntegrationEvent.
final readonly class OrderShipped implements IntegrationEvent
{
    use IntegrationEventBehavior;

    public function __construct(public string $orderId)
    {
    }
}

# Bump revision() only when the public payload schema changes.
final readonly class PaymentConfirmed implements IntegrationEvent
{
    use IntegrationEventBehavior;

    public function revision(): Revision
    {
        return Revision::of(value: 2);
    }
}
```

#### Writing a translator

A translator implements the Anti-Corruption Layer between the internal domain model and the public contract.
`supports()` checks `instanceof` on the concrete domain event class. `translate()` constructs and returns the
integration event.

```php
<?php

declare(strict_types=1);

use TinyBlocks\BuildingBlocks\Event\EventRecord;
use TinyBlocks\BuildingBlocks\Event\IntegrationEvent;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslator;

final readonly class OrderPlacedTranslator implements IntegrationEventTranslator
{
    public function supports(EventRecord $record): bool
    {
        return $record->event instanceof OrderPlaced;
    }

    public function translate(EventRecord $record): IntegrationEvent
    {
        return new OrderShipped(orderId: $record->event->orderId);
    }
}
```

#### Registering translators

Pass an `IntegrationEventTranslators` collection to the repository constructor. Lookup follows first-match-wins
semantics: the first translator whose `supports()` returns `true` is used.

```php
<?php

declare(strict_types=1);

use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslators;
use TinyBlocks\Outbox\DoctrineOutboxRepository;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;

$repository = new DoctrineOutboxRepository(
    connection: $connection,
    serializers: PayloadSerializers::createFrom(elements: [
        new PayloadSerializerReflection()
    ]),
    translators: IntegrationEventTranslators::createFrom(elements: [
        new OrderPlacedTranslator(),
        new PaymentReceivedTranslator()
    ])
);
```

#### Domain events without translators

Domain events that have no registered translator are persisted as well, carrying the domain event itself. The
`event_type` and `revision` columns take the domain event's own `eventType()` and `revision()`, and the payload has the
shape described in [Default payload](#default-payload). No `PayloadSerializer` is consulted on this path.
Registering a translator remains the explicit opt-in for shaping the public contract: it replaces the persisted
payload with the integration event produced by the Anti-Corruption Layer.

Such a row is an internal fact of the bounded context, in the same table as the public events. The relay has to tell
them apart, see [Choosing what leaves the bounded context](#choosing-what-leaves-the-bounded-context).

```php
<?php

declare(strict_types=1);

use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslators;
use TinyBlocks\Outbox\DoctrineOutboxRepository;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;

# InventoryReserved has no translator registered: its row carries the domain event itself,
# with event_type InventoryReserved and a payload with every property it declares.
$repository = new DoctrineOutboxRepository(
    connection: $connection,
    serializers: PayloadSerializers::createFrom(elements: [
        new PayloadSerializerReflection()
    ]),
    translators: IntegrationEventTranslators::createFrom(elements: [
        new OrderPlacedTranslator()
    ])
);
```

### Default payload

Events without a translator, and integration events handled by `PayloadSerializerReflection`, are written by
[`tiny-blocks/mapper`](https://github.com/tiny-blocks/mapper). The payload is always a JSON object keyed by property
name, for one property as for many:

| Property of the event                    | In the payload                                                  |
|------------------------------------------|-----------------------------------------------------------------|
| None                                     | `{}`                                                            |
| Scalar or `null`                         | The value.                                                      |
| Array or collection                      | A list, or an object when the keys are not a sequence from zero. |
| Backed enum                              | Its value.                                                      |
| Pure enum                                | Its name.                                                       |
| `DateTimeInterface`                      | `2026-02-13T08:49:44+00:00`, in seconds.                        |
| `Utc` of building-blocks                 | `2026-02-13T08:49:44.931408+00:00`, in microseconds.            |
| Value object with one property           | The value of that property.                                     |
| Value object with two or more properties | An object keyed by property name.                               |

Up to 7.x an event with one property was written without the name of the property, and an event with none was written as
`[]`. The [upgrade guide](https://github.com/tiny-blocks/outbox/blob/main/UPGRADE.md) shows how to read and convert
those rows.

#### Hiding a property

Every property that the event declares is written, **including the private and protected ones**. To keep one out of the
outbox, mark it with `Transient`:

```php
<?php

declare(strict_types=1);

use TinyBlocks\BuildingBlocks\Event\DomainEvent;
use TinyBlocks\BuildingBlocks\Event\DomainEventBehavior;
use TinyBlocks\Mapper\Transient;

# The payload is {"customerId":"...","segment":"..."}.
final readonly class CustomerRegistered implements DomainEvent
{
    use DomainEventBehavior;

    public function __construct(
        public string $customerId,
        private string $segment,
        #[Transient] private string $document
    ) {
    }

    public function eventType(): string
    {
        return 'CustomerRegistered';
    }
}
```

#### Keeping the microseconds of dates

A native date is written in seconds. `preservingMicroseconds()` returns a copy that writes
`2026-02-13T08:49:44.931408+00:00` instead. The repository decides for the events without a translator, and the
serializer decides for the integration events:

```php
<?php

declare(strict_types=1);

use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslators;
use TinyBlocks\Outbox\DoctrineOutboxRepository;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;

$repository = new DoctrineOutboxRepository(
    connection: $connection,
    serializers: PayloadSerializers::createFrom(elements: [
        new PayloadSerializerReflection()->preservingMicroseconds()
    ]),
    translators: IntegrationEventTranslators::createFrom(elements: [
        new OrderPlacedTranslator()
    ])
)->preservingMicroseconds();
```

It changes the text that the consumers receive, so check that they read a date with a fraction before you turn it on.

### Customizing the table layout

`TableLayout::builder()` controls the table name. `Columns::builder()` renames individual columns and switches identity
column storage between BINARY(16) and STRING.

```php
<?php

declare(strict_types=1);

use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslators;
use TinyBlocks\Outbox\DoctrineOutboxRepository;
use TinyBlocks\Outbox\Schema\Columns;
use TinyBlocks\Outbox\Schema\IdentityColumnType;
use TinyBlocks\Outbox\Schema\TableLayout;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;

$tableLayout = TableLayout::builder()
    ->withColumns(columns: Columns::builder()
        ->withId(name: 'id', type: IdentityColumnType::STRING)
        ->withEventType(name: 'kind')
        ->withAggregateId(name: 'aggregate_id', type: IdentityColumnType::STRING)
        ->withAggregateType(name: 'entity_class')
        ->withAggregateVersion(name: 'position')
        ->build())
    ->withTableName(tableName: 'my_outbox')
    ->build();

$repository = new DoctrineOutboxRepository(
    connection: $connection,
    serializers: PayloadSerializers::createFrom(elements: [new PayloadSerializerReflection()]),
    translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()]),
    tableLayout: $tableLayout
);
```

All `Columns::builder()` methods are optional. Omit any method to keep its default. `withId` and `withAggregateId`
require both `name:` and `type:`, all other methods require only `name:`.

| Method                          | Default column name | Default type | Description                                                      |
|---------------------------------|---------------------|:------------:|------------------------------------------------------------------|
| `withId(name:, type:)`          | `id`                |   `BINARY`   | Renames the event id column and/or changes its storage type.     |
| `withPayload(name:)`            | `payload`           |              | Renames the event payload column.                                |
| `withRevision(name:)`           | `revision`          |              | Renames the schema revision column.                              |
| `withEventType(name:)`          | `event_type`        |              | Renames the event type column.                                   |
| `withOccurredAt(name:)`         | `occurred_at`       |              | Renames the event timestamp column.                              |
| `withAggregateId(name:, type:)` | `aggregate_id`      |   `BINARY`   | Renames the aggregate id column and/or changes its storage type. |
| `withAggregateType(name:)`      | `aggregate_type`    |              | Renames the aggregate type column.                               |
| `withAggregateVersion(name:)`   | `aggregate_version` |              | Renames the aggregate version column.                            |
| `withCreatedAt(name:)`          | `created_at`        |              | Renames the record creation timestamp column.                    |

`TableLayout::builder()` controls the table name, columns, and unique constraint name.

| Method                        | Default                                                           | Description.                                                       |
|-------------------------------|-------------------------------------------------------------------|--------------------------------------------------------------------|
| `withColumns(columns:)`       | Default column names.                                             | Provides a custom `Columns` configuration.                         |
| `withTableName(tableName:)`   | `outbox_events`                                                   | Sets the outbox table name.                                        |
| `withUniqueConstraint(name:)` | `unq_outbox_events_aggregate_type_aggregate_id_aggregate_version` | Sets the unique constraint name used to detect duplicate versions. |

The DDL example uses `unq_outbox_events_aggregate_type_aggregate_id_aggregate_version` as the unique constraint name.
The library expects this name by default, if you rename it in your DDL, configure it via
`TableLayout::builder()->withUniqueConstraint(name: 'your_name')->build()`.

The library reads the name of the constraint in the message of the violation. MySQL, MariaDB, PostgreSQL, and SQL Server
write it there. SQL Server is not covered by the tests. SQLite does not write it, so with SQLite every unique violation
becomes `DuplicateOutboxEvent`.

### Writing a custom payload serializer

`PayloadSerializerReflection` covers integration events that need no more than the
[default payload](#default-payload). Implement `PayloadSerializer` explicitly for integration events that need another
shape. Payload serializers apply to translated records only: rows persisted without a translator serialize the domain
event by reflection and never consult the `PayloadSerializers` collection.

Both `supports()` and `serialize()` receive the full `IntegrationEventRecord`, giving access to `$record->event`
(the `IntegrationEvent`), `$record->aggregateType`, `$record->aggregateId`, `$record->aggregateVersion`, and all
other envelope fields when routing or shaping the payload.

Use `match (true)` in `serialize()` to handle multiple integration event types from the same aggregate in a single
serializer:

```php
<?php

declare(strict_types=1);

use TinyBlocks\BuildingBlocks\Event\IntegrationEventRecord;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslators;
use TinyBlocks\Outbox\DoctrineOutboxRepository;
use TinyBlocks\Outbox\Serialization\PayloadSerializer;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;
use TinyBlocks\Outbox\Serialization\SerializedPayload;

final readonly class OrderEventSerializer implements PayloadSerializer
{
    public function supports(IntegrationEventRecord $record): bool
    {
        return $record->event instanceof OrderShipped || $record->event instanceof OrderCanceled;
    }

    public function serialize(IntegrationEventRecord $record): SerializedPayload
    {
        return match (true) {
            $record->event instanceof OrderShipped => SerializedPayload::from(
                payload: json_encode(['orderId' => $record->event->orderId], JSON_THROW_ON_ERROR)
            ),
            $record->event instanceof OrderCanceled => SerializedPayload::from(
                payload: json_encode(
                    ['orderId' => $record->event->orderId, 'reason' => $record->event->reason],
                    JSON_THROW_ON_ERROR
                )
            )
        };
    }
}

# Register custom serializers before PayloadSerializerReflection.
# PayloadSerializerReflection always returns true from supports(), so it must come last.
$repository = new DoctrineOutboxRepository(
    connection: $connection,
    serializers: PayloadSerializers::createFrom(elements: [
        new OrderEventSerializer(),
        new PayloadSerializerReflection()
    ]),
    translators: IntegrationEventTranslators::createFrom(elements: [
        new OrderPlacedTranslator(),
        new OrderCanceledTranslator()
    ])
);
```

`SerializedPayload::from()` validates the JSON string at construction time and throws `InvalidPayloadJson` if the JSON
is malformed, before the INSERT is attempted. The message tells the size of the text and the reason, never the content.
When building the JSON from an array, prefer `SerializedPayload::fromArray($array)` over
`SerializedPayload::from(json_encode($array, JSON_THROW_ON_ERROR))`. The library handles encoding internally.

### Event schema versioning

Each integration event declares its schema revision via `IntegrationEvent::revision()`. `IntegrationEventBehavior`
provides the default implementation, returning revision 1. Override `revision()` when the integration event's payload
structure changes in a backward-incompatible way:

```php
<?php

declare(strict_types=1);

use TinyBlocks\BuildingBlocks\Event\IntegrationEvent;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventBehavior;
use TinyBlocks\BuildingBlocks\Event\Revision;

# Revision 2: a currency field was added to the public contract. Override revision() to declare the schema bump.
final readonly class OrderShipped implements IntegrationEvent
{
    use IntegrationEventBehavior;

    public function __construct(public string $orderId, public string $currency)
    {
    }

    public function revision(): Revision
    {
        return Revision::of(value: 2);
    }
}
```

The `revision` column stored in the outbox lets downstream consumers detect schema changes.
`tiny-blocks/building-blocks` provides `Upcaster`, `Upcasters`, `IntermediateEvent`, and `SingleUpcasterBehavior` to
migrate events from older revisions to the current schema on the read side.

### Reading the outbox from a relay

The library only writes. A relay is a separate process that reads the rows and publishes them, and it decides whether an
event is lost, repeated, or delivered out of order.

#### Polling the rows not relayed yet

**Do not keep a cursor**, such as `id > :last` or `created_at > :last`. Both values are set before the commit. A
transaction that starts first and commits last leaves a row behind the cursor, and that event is never published. Record
what was relayed in the row instead. The library never writes to columns that it does not know, so the relay can have
its own.

On MySQL and MariaDB:

```sql
ALTER TABLE outbox_events
    ADD COLUMN relayed_at TIMESTAMP(6) NULL DEFAULT NULL,
    ADD INDEX idx_outbox_events_relayed_at_id (relayed_at, id);
```

On PostgreSQL, where the index holds only the pending rows:

```sql
ALTER TABLE outbox_events ADD COLUMN relayed_at TIMESTAMPTZ(6);
CREATE INDEX idx_outbox_events_pending ON outbox_events (id) WHERE relayed_at IS NULL;
```

Each turn of the relay is one transaction. `SKIP LOCKED` lets several relays work at the same time without taking the
same rows. It exists in MySQL 8.0, in MariaDB 10.6, and in PostgreSQL:

```sql
SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
START TRANSACTION;

SELECT id, payload, revision, event_type, occurred_at, aggregate_id, aggregate_type, aggregate_version
FROM outbox_events
WHERE relayed_at IS NULL
ORDER BY id
LIMIT 100
FOR UPDATE SKIP LOCKED;

-- Publish the rows, wait for the confirmation of the broker, and then mark every row of the batch.
UPDATE outbox_events SET relayed_at = CURRENT_TIMESTAMP(6) WHERE id IN (...);

COMMIT;
```

On MySQL and MariaDB keep the `READ COMMITTED` line. With the default isolation level the query also locks the gap after
the last row, and every `push()` waits until the relay commits. On PostgreSQL that line has to come after
`START TRANSACTION`, and it can be left out because `READ COMMITTED` is the default.

A relay that reads the log of the database (change data capture) receives the rows in commit order and needs none of
this.

#### Choosing what leaves the bounded context

The table holds two kinds of rows: integration events, which are a public contract, and domain events without a
translator, which are internal. No column tells them apart. Keep in the relay the list of the `event_type` values that
may be published, and mark the other rows as relayed without publishing them. A relay that publishes every row turns the
internal model into a contract, and each change in it can break a consumer.

#### Order and duplicates

* **Duplicates.** A relay that stops after publishing and before its commit publishes the batch again. Delivery is at
  least once, so the consumers have to ignore an `id` that they already processed.
* **Order of one aggregate.** `aggregate_version` has no gaps and no repetition. With more than one relay, one of them
  can publish version 2 while another still holds version 1. Use a single relay, or divide the aggregates among the
  relays by a hash of `aggregate_id`, or let the consumers check `aggregate_version`.
* **Order among aggregates.** It does not exist. The order by `id` or by `created_at` is close to the real one, and it
  is never a guarantee.

#### Removing old rows

Delete the rows by `relayed_at`, some time after they were relayed. The unique constraint only finds a lost update while
the row with the same version is in the table, so a row removed right after its publication does not protect against a
writer that is still working with the older state.

## FAQ

### 01. Why don't I need a custom serializer for each integration event?

`PayloadSerializerReflection` delegates to [`tiny-blocks/mapper`](https://github.com/tiny-blocks/mapper), which
serializes any integration event by reflection, in the shape described in [Default payload](#default-payload). It always
returns `true` from `supports()`, making it a universal catch-all when registered last in
`PayloadSerializers::createFrom()`. Only integration events that need a payload shape different from the default require
an explicit serializer.

### 02. What is the difference between revision and aggregate_version?

`revision` is a schema version declared on the **integration event class** via `IntegrationEvent::revision()`. It
starts at 1 and is bumped when the event's public payload structure changes. `aggregate_version` is the
**aggregate's internal version counter**, incremented once per recorded event and used for optimistic offline
locking. They are independent: `revision` tracks integration event schema evolution, `aggregate_version` tracks
the position of an event within a single aggregate's history.

### 03. Why does push require an active transaction?

The Transactional Outbox pattern's core guarantee is that the outbox record is committed atomically with the aggregate
state change. If `push()` were allowed outside a transaction, a crash between the aggregate save and the outbox write
would leave one side committed and the other lost. `OutboxRequiresActiveTransaction` makes this contract explicit.
Calling `push()` without an active `beginTransaction()` is always a programming error.

### 04. When does each duplication exception fire?

`DuplicateOutboxEvent` fires when an `EventRecord` with the same `id` already exists in the outbox (PRIMARY KEY
violation). `DuplicateAggregateVersion` fires when two records share the same `aggregate_type`, `aggregate_id`, and
`aggregate_version` (`unq_outbox_events_aggregate_type_aggregate_id_aggregate_version` constraint violation). The
latter typically indicates concurrent producers writing to the same aggregate version without proper locking. Both
extend `RuntimeException` and can be caught independently for precise idempotency handling.

### 05. Why is BINARY(16) the default for identity columns?

UUID identifiers are 128 bits, which fit exactly in 16 bytes. Storing them as `BINARY(16)` instead of `VARCHAR(36)`
saves 20 bytes per row on each identity column and indexes more efficiently in B-tree structures. Aggregate identities
that are not UUID strings, for example ULID, snowflake, integer, or opaque strings, must configure
`IdentityColumnType::STRING` via `Columns::builder()` and use a compatible column type in the schema.

### 06. Does this library read events from the outbox?

No. `OutboxRepository` is a write-only interface. Reading, relaying, and processing outbox records is the
responsibility of a separate relay worker, which is outside the scope of this library. See
[Reading the outbox from a relay](#reading-the-outbox-from-a-relay) for what it has to take care of.

### 07. How are outbox records ordered?

Per-aggregate ordering is guaranteed by `aggregate_version`: a monotonic counter, unique per aggregate, that advances by
one for each recorded event. There is no order among aggregates. The UUID v7 of `id` and `created_at` are both set
before the commit, so they are good enough to sort a batch and wrong as a cursor: a row whose transaction commits late
appears behind the ones already read. See
[Polling the rows not relayed yet](#polling-the-rows-not-relayed-yet). `occurred_at` records when the domain event
happened in the producing process and is subject to clock skew, do not use it as a primary ordering source.

### 08. Why does PayloadSerializer receive IntegrationEventRecord instead of IntegrationEvent?

Routing and shaping decisions often depend on context beyond the event payload itself. For example, a single serializer
may handle integration events from a specific aggregate type (`$record->aggregateType === 'Order'`), or the payload
shaping may vary based on the aggregate version (`$record->aggregateVersion`). Receiving the full
`IntegrationEventRecord` in both `supports()` and `serialize()` gives serializers access to all available envelope
context without requiring any additional indirection.

### 09. How does the library handle transient database errors?

The library catches `UniqueConstraintViolationException` to differentiate `DuplicateAggregateVersion` from
`DuplicateOutboxEvent`. All other DBAL exceptions, including transient errors like deadlocks (`DeadlockException`),
lock wait timeouts (`LockWaitTimeoutException`), and connection failures (`ConnectionLost`), propagate unchanged to the
caller.

The consumer is responsible for any retry policy. A common pattern is to wrap the unit of work (aggregate save +
outbox push) in a retry loop that catches transient exceptions and re-executes the entire transaction.

### 10. Why are domain events without a translator persisted instead of skipped?

The outbox table registers every domain fact. The unique constraint over `aggregate_type`, `aggregate_id`, and
`aggregate_version` can only detect lost updates when every state transition writes a row. Skipping untranslated
events would leave gaps in the aggregate's history and let two concurrent producers commit the same aggregate version
unnoticed. Untranslated events are therefore persisted carrying the domain event itself, with its own type, revision,
and a reflection-produced payload. Registering a translator remains the explicit opt-in for shaping the public
contract that crosses the bounded-context boundary.

### 11. Why doesn't the library accept a DomainEvent directly for publication?

The Anti-Corruption Layer rationale established in `tiny-blocks/building-blocks` applies here (see Vaughn Vernon,
*Implementing Domain-Driven Design*, Addison-Wesley, 2013, Chapter 3, "Context Maps"). The public contract must evolve
independently of the internal model. Accepting a domain event directly reintroduces the coupling that the integration
event abstraction exists to eliminate: every change to the domain event's shape would affect external consumers. The
cost of writing a translator is small and the gain in contract stability is the entire reason for the design. See
the `IntegrationEventTranslator` documentation in `tiny-blocks/building-blocks` for the full rationale.

## License

Outbox is licensed under [MIT](LICENSE).

## Contributing

Please follow the [contributing guidelines](https://github.com/tiny-blocks/.github/blob/main/CONTRIBUTING.md) to
contribute to the project.
