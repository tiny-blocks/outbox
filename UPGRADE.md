# Upgrade from 7.x to 8.0

No class, method or parameter was removed or renamed. The major version marks one change: an event with one property, or
with none, is now stored as a JSON object, like every other event.

## What changed

| Subject                                             | 7.x                                                                      | 8.0                                                                    |
|-----------------------------------------------------|--------------------------------------------------------------------------|------------------------------------------------------------------------|
| Default payload of an event with one property       | The value without the name of the property, `["order-123"]`.             | An object, `{"orderId":"order-123"}`.                                  |
| Default payload of an event without properties      | `[]`                                                                     | `{}`                                                                   |
| Default payload of an event with several properties | An object.                                                               | The same bytes.                                                        |
| Payload of your own serializers                     | What the serializer returns.                                             | The same.                                                              |
| `CompoundIdentity`, or another value with no text   | Stored as `Array`, or as an empty text, or refused with an error of PHP. | Raises `UnsupportedAggregateIdentity`, which names the aggregate type. |
| Identity that wraps a `Uuid` of building-blocks     | Refused with an error of PHP.                                            | Stored.                                                                |
| MariaDB                                             | Every `push()` failed, because of the offset in `occurred_at`.           | Works.                                                                 |
| PostgreSQL with `IdentityColumnType::BINARY`        | Every `push()` failed.                                                   | Works, with `BYTEA` columns.                                           |
| Message of `InvalidPayloadJson`                     | The whole payload.                                                       | The size of the payload and the reason.                                |

## Events with one property or none

The change reaches the events that declare one property, or none, not counting those marked with `Transient`, when their
payload comes from one of these places:

- An event without a translator.
- `PayloadSerializerReflection`.
- `SerializedPayload::fromEvent()`.

The old form depends on the value of the property:

| Property                                              | 7.x                               | 8.0                                         |
|-------------------------------------------------------|-----------------------------------|---------------------------------------------|
| Scalar, date, enum, or value object with one property | `["order-123"]`                   | `{"orderId":"order-123"}`                   |
| List                                                  | `["SKU-1","SKU-2"]`               | `{"skus":["SKU-1","SKU-2"]}`                |
| Value object with several properties                  | `{"cents":1050,"currency":"BRL"}` | `{"price":{"cents":1050,"currency":"BRL"}}` |

The columns do not tell which form a row has. `revision` changes only when the event changes it, so raise `revision()`
of these events in the same release if your consumers choose how to read by it.

One more case is rare: an event class that is itself an enum, a `Traversable`, or marked with `ScalarCodec` of the
mapper was written as its value or its elements. It is now an object with its properties too, whatever their number.

### Upgrading without losing an event

1. Find the events with one property or none.
2. Release the consumers and the relay first, reading both forms.
3. Release the application with version 8.0.
4. When no row and no message in the old form is left, remove the reading of the old form.

A consumer that reads both forms of an event whose property is a scalar:

```php
<?php

declare(strict_types=1);

$payload = json_decode('["order-123"]', true, flags: JSON_THROW_ON_ERROR);

$orderId = array_is_list($payload) ? $payload[0] : $payload['orderId'];

echo $orderId; # order-123
```

### Rewriting the stored rows

It is only needed when something still reads the old rows. Run one statement for each type of event, with the name of
the property, after the application writes the new form. Each statement skips the rows already in the new form.

On MySQL and MariaDB, for a scalar, for a list, and for a value object with several properties:

```sql
UPDATE outbox_events
SET payload = JSON_OBJECT('orderId', JSON_EXTRACT(payload, '$[0]'))
WHERE event_type = 'OrderPlaced' AND JSON_TYPE(payload) = 'ARRAY';

UPDATE outbox_events
SET payload = JSON_OBJECT('skus', JSON_EXTRACT(payload, '$'))
WHERE event_type = 'CartReviewed' AND JSON_TYPE(payload) = 'ARRAY';

UPDATE outbox_events
SET payload = JSON_OBJECT('price', JSON_EXTRACT(payload, '$'))
WHERE event_type = 'PriceChanged' AND JSON_CONTAINS_PATH(payload, 'one', '$.price') = 0;
```

On PostgreSQL with `JSONB`, for the same three:

```sql
UPDATE outbox_events
SET payload = jsonb_build_object('orderId', payload -> 0)
WHERE event_type = 'OrderPlaced' AND jsonb_typeof(payload) = 'array';

UPDATE outbox_events
SET payload = jsonb_build_object('skus', payload)
WHERE event_type = 'CartReviewed' AND jsonb_typeof(payload) = 'array';

UPDATE outbox_events
SET payload = jsonb_build_object('price', payload)
WHERE event_type = 'PriceChanged' AND payload -> 'price' IS NULL;
```

## Aggregate identities

`push()` accepts an identity whose value is a scalar, a `Stringable` or a `TinyBlocks\BuildingBlocks\Uuid`. For any
other value, `null` included, it raises `TinyBlocks\Outbox\Exceptions\UnsupportedAggregateIdentity`, which extends
`RuntimeException`. An `IdentityColumn` of your own is not affected, and still receives the value as it is.

If an aggregate with a `CompoundIdentity` was stored with `IdentityColumnType::STRING`, look for rows with a lost
identity:

```sql
SELECT id, aggregate_type, aggregate_version FROM outbox_events WHERE aggregate_id IN ('Array', '');
```

The identity cannot be recovered from the column, only from the payload when the event carries it. The README shows how
to give a compound identity a text form.

## Dates in the payload

Nothing changes by default: a native date is still written in seconds. To keep the microseconds, call
`preservingMicroseconds()` on the repository, on `PayloadSerializerReflection`, or on both. Release the consumers first,
because the text of the dates changes.

## Tests with SQLite

The bytes of a `BINARY` identity are now bound as binary, so SQLite stores them as `BLOB`, where it used to store
`TEXT`. A test that looks for a row by those bytes has to bind them with `Doctrine\DBAL\ParameterType::BINARY`. MySQL
stores the same bytes as before, and its queries do not change.
