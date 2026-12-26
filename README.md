# Outbox

[![License](https://img.shields.io/badge/license-MIT-green)](https://github.com/tiny-blocks/outbox/blob/main/LICENSE)

* [Overview](#overview)
* [Installation](#installation)
* [How to use](#how-to-use)
    + [Creating the table](#creating-the-table)
        - [MySQL and MariaDB](#mysql-and-mariadb)
        - [PostgreSQL](#postgresql)
    + [Storing the events of an aggregate](#storing-the-events-of-an-aggregate)
    + [Publishing integration events](#publishing-integration-events)
    + [Payload](#payload)
        - [Writing a payload serializer](#writing-a-payload-serializer)
    + [Table and column names](#table-and-column-names)
    + [Aggregate identities that are not UUIDs](#aggregate-identities-that-are-not-uuids)
    + [Reading the outbox from a relay](#reading-the-outbox-from-a-relay)
* [FAQ](#faq)
* [License](#license)
* [Contributing](#contributing)

## Overview

Saving an aggregate and publishing its events are two separate writes, and a failure between them loses one of the two.
Outbox implements the Transactional Outbox pattern: it writes the events to a table of the same database, in the same
transaction as the aggregate, through Doctrine DBAL.

It only writes. A separate process, the relay, reads the table and publishes the events, and you provide it. The
aggregates and the events come from [tiny-blocks/building-blocks](https://github.com/tiny-blocks/building-blocks).

## Installation

```bash
composer require tiny-blocks/outbox
```

## How to use

### Creating the table

The library does not create the table. Add it in a migration of your own.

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

The unique constraint finds two processes that changed the same version of an aggregate at the same time. Do not leave
it out.

#### MySQL and MariaDB

```sql
CREATE TABLE outbox_events
(
    id                BINARY(16)   NOT NULL,
    payload           JSON         NOT NULL,
    revision          INT          NOT NULL,
    event_type        VARCHAR(255) NOT NULL,
    occurred_at       TIMESTAMP(6) NOT NULL,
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

MySQL needs version 8.0.19 or later. On MariaDB:

* Keep the sessions in UTC with `SET time_zone = '+00:00'`. In a time zone with daylight saving time, `occurred_at` can
  be one hour off.
* When the connection sets `serverVersion`, write the one of MariaDB, such as `11.8.2-MariaDB`.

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
    CONSTRAINT unq_outbox_events_aggregate_type_aggregate_id_aggregate_version
        UNIQUE (aggregate_type, aggregate_id, aggregate_version)
);
```

* A `UUID` column receives text, so set both identities to `IdentityColumnType::STRING`, as shown in
  [Table and column names](#table-and-column-names).
* `JSONB` refuses the null character (`\u0000`) and does not keep the order of the keys. Use `JSON` when that matters.

### Storing the events of an aggregate

Call `push()` with the events of the aggregate, inside the transaction that saves its state and through the same
connection.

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

$outbox = new DoctrineOutboxRepository(
    connection: $connection,
    serializers: PayloadSerializers::createFrom(elements: [new PayloadSerializerReflection()]),
    translators: IntegrationEventTranslators::createFromEmpty()
);

$order = Order::place(id: new OrderId(value: Uuid::generateV7()), item: 'book');

# transactional() commits at the end, and rolls back when an exception is thrown.
$connection->transactional(static function () use ($order, $outbox): void {
    # Save the state of the order here, through the same connection.
    $outbox->push(records: $order->pullEvents());
});

$connection->fetchOne('SELECT event_type FROM outbox_events'); # OrderPlaced
$connection->fetchOne('SELECT payload FROM outbox_events');    # {"item": "book"}
```

Every event becomes one row. The library opens no transaction, and it does not retry. Roll back when `push()` throws,
then load the aggregate again before a new attempt, because `pullEvents()` already emptied it.

| Exception                         | Raised when                                                                         |
|-----------------------------------|-------------------------------------------------------------------------------------|
| `OutboxRequiresActiveTransaction` | There is no open transaction.                                                       |
| `DuplicateAggregateVersion`       | Another process already wrote this version of the aggregate.                        |
| `DuplicateOutboxEvent`            | An event with the same `id` is already in the table.                                |
| `InvalidPayloadJson`              | The payload is not valid JSON, or cannot be encoded. The message hides the content. |
| `PayloadSerializerNotConfigured`  | No serializer supports the integration event.                                       |
| `UnsupportedAggregateIdentity`    | The [identity](#aggregate-identities-that-are-not-uuids) does not fit in a column.  |

All of them are in `TinyBlocks\Outbox\Exceptions` and extend `RuntimeException`. Other database errors, such as a
deadlock or a lost connection, are the exceptions of Doctrine DBAL.

In your classes, depend on the interface `OutboxRepository`, which `DoctrineOutboxRepository` implements.

### Publishing integration events

By default the row carries the domain event itself, which is an internal detail of your model. To give other systems a
stable contract, translate it into an integration event. The row then has the type, the revision, and the payload of the
integration event.

```php
<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use TinyBlocks\BuildingBlocks\Event\DomainEvent;
use TinyBlocks\BuildingBlocks\Event\DomainEventBehavior;
use TinyBlocks\BuildingBlocks\Event\EventRecord;
use TinyBlocks\BuildingBlocks\Event\IntegrationEvent;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventBehavior;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslator;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventTranslators;
use TinyBlocks\Outbox\DoctrineOutboxRepository;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;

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

# A pushed OrderPlaced is stored with event_type PurchaseReceived and payload {"product": "book"}.
$outbox = new DoctrineOutboxRepository(
    connection: DriverManager::getConnection(params: ['driver' => 'pdo_mysql', 'host' => '127.0.0.1']),
    serializers: PayloadSerializers::createFrom(elements: [new PayloadSerializerReflection()]),
    translators: IntegrationEventTranslators::createFrom(elements: [new OrderPlacedTranslator()])
);
```

* The first translator that supports the record is used.
* `event_type` is the short class name of the integration event, so renaming the class changes the contract.
* Override `revision()` in the integration event when its fields change. The default is `1`.

### Payload

The payload is a JSON object with **every property of the event, the private and protected ones included**. Mark with
`Transient` what must not be stored, such as personal data or a secret.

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

# The payload that the repository writes for this event.
echo SerializedPayload::fromEvent(event: $event)->toJson();
# {"plan":"annual","customerId":"cus-1","registeredAt":"2026-02-13T08:49:44+00:00"}
```

| Property                                 | In the payload                                                   |
|------------------------------------------|------------------------------------------------------------------|
| Array or collection                      | A list, or an object when the keys are not a sequence from zero. |
| Backed enum, pure enum                   | Its value, or its name.                                          |
| `DateTimeInterface`                      | ISO 8601 text, in seconds.                                       |
| `Utc` of building-blocks                 | ISO 8601 text, with microseconds.                                |
| Value object with one property           | The value of that property.                                      |
| Value object with two or more properties | An object keyed by property name.                                |

An event without properties becomes `{}`. To keep the microseconds of native dates, call `preservingMicroseconds()`. It
returns a copy, and there is one for each kind of event:

```php
$outbox = $outbox->preservingMicroseconds();                              # events without a translator
$serializer = new PayloadSerializerReflection()->preservingMicroseconds(); # integration events
```

#### Writing a payload serializer

Implement `PayloadSerializer` when an integration event needs another shape. The record gives the event and its
`aggregateId`, `aggregateType`, `aggregateVersion`, and `occurredAt`.

```php
<?php

declare(strict_types=1);

use TinyBlocks\BuildingBlocks\Event\IntegrationEvent;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventBehavior;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventRecord;
use TinyBlocks\Outbox\Serialization\PayloadSerializer;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;
use TinyBlocks\Outbox\Serialization\PayloadSerializers;
use TinyBlocks\Outbox\Serialization\SerializedPayload;

final readonly class PurchaseReceived implements IntegrationEvent
{
    use IntegrationEventBehavior;

    public function __construct(public string $product)
    {
    }
}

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

# Pass it as the serializers of the repository. PayloadSerializerReflection supports every event, so it comes last.
$serializers = PayloadSerializers::createFrom(elements: [
    new PurchaseReceivedSerializer(),
    new PayloadSerializerReflection()
]);
```

* Serializers apply only to integration events. An event without a translator never reaches them.
* `SerializedPayload::from()` takes JSON text that is ready.

### Table and column names

Pass a `TableLayout` when your table differs from the default one. This layout is for the `UUID` columns of PostgreSQL,
with another table name:

```php
<?php

declare(strict_types=1);

use TinyBlocks\Outbox\Schema\Columns;
use TinyBlocks\Outbox\Schema\IdentityColumnType;
use TinyBlocks\Outbox\Schema\TableLayout;

$columns = Columns::builder()
    ->withId(name: 'id', type: IdentityColumnType::STRING)
    ->withAggregateId(name: 'aggregate_id', type: IdentityColumnType::STRING)
    ->build();

# Pass it as the tableLayout of the repository.
$tableLayout = TableLayout::builder()
    ->withColumns(columns: $columns)
    ->withTableName(tableName: 'order_events')
    ->withUniqueConstraint(name: 'unq_order_events_version')
    ->build();
```

| Builder                  | Methods                                                                                                                                           |
|--------------------------|---------------------------------------------------------------------------------------------------------------------------------------------------|
| `TableLayout::builder()` | `withColumns(columns:)`, `withTableName(tableName:)`, `withUniqueConstraint(name:)`                                                               |
| `Columns::builder()`     | `withId(name:, type:)`, `withAggregateId(name:, type:)`                                                                                           |
| `Columns::builder()`     | With `name:` only: `withPayload`, `withRevision`, `withEventType`, `withOccurredAt`, `withAggregateType`, `withAggregateVersion`, `withCreatedAt` |

* What you leave out keeps the default. The type of both identities is `IdentityColumnType::BINARY` by default, which
  stores the 16 bytes of a UUID.
* The name of the constraint must be the one in the database, or a `DuplicateAggregateVersion` is reported as a
  `DuplicateOutboxEvent`. PostgreSQL cuts names at 63 characters. SQLite never reports the name, so there it is always a
  `DuplicateOutboxEvent`.

### Aggregate identities that are not UUIDs

For an integer, a ULID, or any other text, use `IdentityColumnType::STRING` in `withAggregateId()` and a text column. On
MySQL and MariaDB give it a binary collation, so that two identities that differ only by case stay different:

```sql
aggregate_id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
```

The value of the identity has to be a scalar, a `Stringable`, or a `Uuid`. A `CompoundIdentity` returns an array and
raises `UnsupportedAggregateIdentity`, so give it a text form:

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

echo new AppointmentId(tenantId: 'tenant-1', practitionerId: 'pra-42')->identityValue(); # ["tenant-1","pra-42"]
```

To convert the values in another way, implement `IdentityColumn` and build the columns with `Columns::from()`.

### Reading the outbox from a relay

Add a column that tells which rows were published. The library ignores the columns that it does not know.

```sql
ALTER TABLE outbox_events
    ADD COLUMN relayed_at TIMESTAMP(6) NULL DEFAULT NULL,
    ADD INDEX idx_outbox_events_relayed_at_id (relayed_at, id);
```

On PostgreSQL:

```sql
ALTER TABLE outbox_events ADD COLUMN relayed_at TIMESTAMPTZ(6);
CREATE INDEX idx_outbox_events_pending ON outbox_events (id) WHERE relayed_at IS NULL;
```

Each turn of the relay is one transaction. `SKIP LOCKED` lets several relays work without taking the same rows. It needs
MySQL 8.0, MariaDB 10.6, or PostgreSQL.

```sql
SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
START TRANSACTION;

SELECT id, payload, revision, event_type, occurred_at, aggregate_id, aggregate_type, aggregate_version
FROM outbox_events
WHERE relayed_at IS NULL
ORDER BY id
LIMIT 100
FOR UPDATE SKIP LOCKED;

-- Publish the rows, wait for the confirmation of the broker, and then mark them.
UPDATE outbox_events SET relayed_at = CURRENT_TIMESTAMP(6) WHERE id IN (...);

COMMIT;
```

* **Isolation level.** On MySQL and MariaDB keep `READ COMMITTED`, or each `push()` waits until the relay commits. On
  PostgreSQL it is the default, so leave that line out.
* **No cursor.** Do not read with `id > :last` or `created_at > :last`. Both values are set before the commit, so a
  transaction that commits late leaves a row behind the cursor, and that event is never published.
* **Internal events.** Publish only the `event_type` values of a list that you keep in the relay, and mark the other
  rows as relayed. No column tells a domain event from an integration event.
* **Duplicates.** A relay that stops before its commit publishes the batch again. Consumers have to ignore an `id` that
  they already processed.
* **Order.** Only the events of one aggregate have an order, given by `aggregate_version`. Several relays can publish
  them out of order. Use a single relay, or make the consumers check the version.
* **Cleaning.** Delete old rows by `relayed_at`, some time after they were published. The unique constraint protects
  only the versions that are still in the table.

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

Yes. `push()` accepts the records of any aggregate, and `pullEvents()` of an `EventSourcingRoot` returns the same type.
The outbox is not an event store: it does not read the events back.

## License

**Outbox** is licensed under [MIT](LICENSE).

## Contributing

Please follow the [contributing guidelines](https://github.com/tiny-blocks/.github/blob/main/CONTRIBUTING.md) to
contribute to the project.
