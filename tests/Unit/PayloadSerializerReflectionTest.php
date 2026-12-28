<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Unit;

use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Rfc4122\UuidV4;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Stringable;
use Test\TinyBlocks\Outbox\Models\EventRecordFactory;
use Test\TinyBlocks\Outbox\Models\OrderPlaced;
use Test\TinyBlocks\Outbox\Models\ParcelNoted;
use Test\TinyBlocks\Outbox\Models\ParcelReceived;
use Test\TinyBlocks\Outbox\Models\PaymentConfirmed;
use Test\TinyBlocks\Outbox\Models\SubscriptionRenewed;
use TinyBlocks\BuildingBlocks\Event\IntegrationEvent;
use TinyBlocks\BuildingBlocks\Event\IntegrationEventRecord;
use TinyBlocks\Mapper\Codec;
use TinyBlocks\Mapper\Mapper;
use TinyBlocks\Mapper\SnakeCase;
use TinyBlocks\Mapper\Subtype;
use TinyBlocks\Outbox\Exceptions\InvalidPayloadJson;
use TinyBlocks\Outbox\Serialization\PayloadSerializerReflection;
use TinyBlocks\Time\Instant;
use TinyBlocks\Time\Period;

final class PayloadSerializerReflectionTest extends TestCase
{
    public function testSerializeWhenDateThenItIsWrittenInSeconds(): void
    {
        /** @Given an integration event whose only property is a date */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new PaymentConfirmed(
                confirmedAt: new DateTimeImmutable('2026-02-13T08:49:44.931408+00:00')
            )
        );

        /** @When the event is serialized */
        $payload = new PayloadSerializerReflection()->serialize(record: $record);

        /** @Then the date is written in seconds */
        self::assertSame('{"confirmedAt":"2026-02-13T08:49:44+00:00"}', $payload->toJson());
    }

    public function testSerializeWhenOmittingNullsThenTheyAreLeftOut(): void
    {
        /** @Given an integration event with a UUID, an interval, a date and a null */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new ParcelReceived(
                note: null,
                parcelId: Uuid::fromString('0190b9a4-7a2c-7000-8000-000000000001'),
                receivedAt: new DateTimeImmutable('2026-02-13T08:49:44.931408+00:00'),
                storageLimit: new DateInterval('P15D')
            )
        );

        /** @When the event is serialized without the nulls */
        $payload = new PayloadSerializerReflection()->omittingNulls()->serialize(record: $record);

        /** @Then the property that is null is left out */
        self::assertSame(
            [
                'parcelId'     => '0190b9a4-7a2c-7000-8000-000000000001',
                'receivedAt'   => '2026-02-13T08:49:44+00:00',
                'storageLimit' => 'P15D'
            ],
            json_decode($payload->toJson(), true)
        );
    }

    public function testSerializeWhenMapperHasNamingThenTheKeysFollowIt(): void
    {
        /** @Given an integration event with a UUID, an interval, a date and a null */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new ParcelReceived(
                note: null,
                parcelId: Uuid::fromString('0190b9a4-7a2c-7000-8000-000000000001'),
                receivedAt: new DateTimeImmutable('2026-02-13T08:49:44.931408+00:00'),
                storageLimit: new DateInterval('P15D')
            )
        );

        /** @And a serializer with a mapper that writes snake case names */
        $serializer = new PayloadSerializerReflection()
            ->withMapper(mapper: Mapper::create()->withNaming(namingStrategy: SnakeCase::create()));

        /** @When the event is serialized */
        $payload = $serializer->serialize(record: $record);

        /** @Then the keys are in snake case, and the UUID and the interval are still texts */
        self::assertSame(
            [
                'note'          => null,
                'parcel_id'     => '0190b9a4-7a2c-7000-8000-000000000001',
                'received_at'   => '2026-02-13T08:49:44+00:00',
                'storage_limit' => 'P15D'
            ],
            json_decode($payload->toJson(), true)
        );
    }

    public function testSerializeWhenOptionsAreCombinedThenEachOneIsKept(): void
    {
        /** @Given an integration event with a UUID, an interval, a date and a null */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new ParcelReceived(
                note: null,
                parcelId: Uuid::fromString('0190b9a4-7a2c-7000-8000-000000000001'),
                receivedAt: new DateTimeImmutable('2026-02-13T08:49:44.931408+00:00'),
                storageLimit: new DateInterval('P15D')
            )
        );

        /** @And a serializer with every option */
        $serializer = new PayloadSerializerReflection()
            ->omittingNulls()
            ->preservingMicroseconds()
            ->withMapper(mapper: Mapper::create()->withNaming(namingStrategy: SnakeCase::create()));

        /** @When the event is serialized */
        $payload = $serializer->serialize(record: $record);

        /** @Then the names, the nulls and the date follow the options */
        self::assertSame(
            [
                'parcel_id'     => '0190b9a4-7a2c-7000-8000-000000000001',
                'received_at'   => '2026-02-13T08:49:44.931408+00:00',
                'storage_limit' => 'P15D'
            ],
            json_decode($payload->toJson(), true)
        );
    }

    public function testSerializeWhenMapperHasItsOwnUuidCodecThenItIsUsed(): void
    {
        /** @Given an integration event with a UUID, an interval, a date and a null */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new ParcelReceived(
                note: null,
                parcelId: Uuid::fromString('0190b9a4-7a2c-7000-8000-000000000001'),
                receivedAt: new DateTimeImmutable('2026-02-13T08:49:44.931408+00:00'),
                storageLimit: new DateInterval('P15D')
            )
        );

        /** @And a mapper that writes a UUID as a URN */
        $mapper = Mapper::create()->withMapping(type: UuidInterface::class, mapping: Codec::from(
            decode: Uuid::fromString(...),
            encode: static fn(UuidInterface $uuid): string => $uuid->getUrn()
        ));

        /** @When the event is serialized with that mapper */
        $payload = new PayloadSerializerReflection()
            ->withMapper(mapper: $mapper)
            ->omittingNulls()
            ->serialize(record: $record);

        /** @Then the UUID is a URN */
        self::assertStringContainsString('"urn:uuid:0190b9a4-7a2c-7000-8000-000000000001"', $payload->toJson());
    }

    public function testSerializeWhenMapperHasItsOwnIntervalCodecThenItIsUsed(): void
    {
        /** @Given an integration event with a UUID, an interval, a date and a null */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new ParcelReceived(
                note: null,
                parcelId: Uuid::fromString('0190b9a4-7a2c-7000-8000-000000000001'),
                receivedAt: new DateTimeImmutable('2026-02-13T08:49:44.931408+00:00'),
                storageLimit: new DateInterval('P15D')
            )
        );

        /** @And a mapper that writes an interval as a number of days */
        $mapper = Mapper::create()->withMapping(type: DateInterval::class, mapping: Codec::from(
            decode: static fn(int $days): DateInterval => new DateInterval(sprintf('P%dD', $days)),
            encode: static fn(DateInterval $interval): int => $interval->d
        ));

        /** @When the event is serialized with that mapper */
        $payload = new PayloadSerializerReflection()->withMapper(mapper: $mapper)->serialize(record: $record);

        /** @Then the interval is a number of days */
        self::assertStringContainsString('"storageLimit":15', $payload->toJson());
    }

    public function testSerializeWhenACopyHasOptionsThenTheOriginalIsUnchanged(): void
    {
        /** @Given an integration event whose only property is null */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new ParcelNoted(note: null)
        );

        /** @And a serializer */
        $serializer = new PayloadSerializerReflection();

        /** @And a copy that omits the nulls */
        $serializer->omittingNulls()->serialize(record: $record);

        /** @When the event is serialized by the original */
        $payload = $serializer->serialize(record: $record);

        /** @Then the null is written */
        self::assertSame('{"note":null}', $payload->toJson());
    }

    public function testSerializeWhenPreservingMicrosecondsThenTheDateKeepsThem(): void
    {
        /** @Given an integration event whose only property is a date */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new PaymentConfirmed(
                confirmedAt: new DateTimeImmutable('2026-02-13T08:49:44.931408+00:00')
            )
        );

        /** @When the event is serialized by a serializer that keeps the microseconds */
        $payload = new PayloadSerializerReflection()->preservingMicroseconds()->serialize(record: $record);

        /** @Then the date keeps its microseconds */
        self::assertSame('{"confirmedAt":"2026-02-13T08:49:44.931408+00:00"}', $payload->toJson());
    }

    public function testSerializeWhenInstantAndPeriodThenTheyAreWrittenInSeconds(): void
    {
        /** @Given an integration event with an instant and a period */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new SubscriptionRenewed(
                term: Period::from(
                    from: Instant::fromString(value: '2026-02-13T08:49:44.931408+00:00'),
                    to: Instant::fromString(value: '2026-03-13T08:49:44.500000+00:00')
                ),
                renewedAt: Instant::fromString(value: '2026-02-13T08:49:44.931408+00:00')
            )
        );

        /** @When the event is serialized */
        $payload = new PayloadSerializerReflection()->serialize(record: $record);

        /** @Then both are written in seconds */
        self::assertSame(
            [
                'term'      => ['from' => '2026-02-13T08:49:44+00:00', 'to' => '2026-03-13T08:49:44+00:00'],
                'renewedAt' => '2026-02-13T08:49:44+00:00'
            ],
            json_decode($payload->toJson(), true)
        );
    }

    public function testSerializeWhenOmittingNullsAndNothingIsLeftThenEmptyObject(): void
    {
        /** @Given an integration event whose only property is null */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new ParcelNoted(note: null)
        );

        /** @When the event is serialized without the nulls */
        $payload = new PayloadSerializerReflection()->omittingNulls()->serialize(record: $record);

        /** @Then it is an empty object */
        self::assertSame('{}', $payload->toJson());
    }

    public function testSerializeWhenTheMapperRefusesAValueThenInvalidPayloadJson(): void
    {
        /** @Given an integration event with a UUID of version 7 */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new ParcelReceived(
                note: null,
                parcelId: Uuid::fromString('0190b9a4-7a2c-7000-8000-000000000001'),
                receivedAt: new DateTimeImmutable('2026-02-13T08:49:44.931408+00:00'),
                storageLimit: new DateInterval('P15D')
            )
        );

        /** @And a mapper that knows only the UUID of version 4 */
        $mapper = Mapper::create()->withMapping(
            type: UuidInterface::class,
            mapping: Subtype::from(cases: ['random' => UuidV4::class], field: 'version', default: null)
        );

        /** @Then an exception that tells the payload cannot be written is thrown */
        $this->expectException(InvalidPayloadJson::class);

        /** @When the event is serialized with that mapper */
        new PayloadSerializerReflection()->withMapper(mapper: $mapper)->serialize(record: $record);
    }

    public function testSerializeWhenMapperHasACodecForAParentOfTheUuidThenItIsUsed(): void
    {
        /** @Given an integration event with a UUID, an interval, a date and a null */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new ParcelReceived(
                note: null,
                parcelId: Uuid::fromString('0190b9a4-7a2c-7000-8000-000000000001'),
                receivedAt: new DateTimeImmutable('2026-02-13T08:49:44.931408+00:00'),
                storageLimit: new DateInterval('P15D')
            )
        );

        /** @And a mapper that writes in uppercase every object with a text form */
        $mapper = Mapper::create()->withMapping(type: Stringable::class, mapping: Codec::from(
            decode: Uuid::fromString(...),
            encode: static fn(Stringable $text): string => strtoupper($text->__toString())
        ));

        /** @When the event is serialized with that mapper */
        $payload = new PayloadSerializerReflection()->withMapper(mapper: $mapper)->serialize(record: $record);

        /** @Then the UUID is in uppercase */
        self::assertStringContainsString('"0190B9A4-7A2C-7000-8000-000000000001"', $payload->toJson());
    }

    public function testSerializeWhenMapperHasACodecForTheEventThenItIsStillAnObject(): void
    {
        /** @Given an integration event whose only property is null */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new ParcelNoted(note: null)
        );

        /** @And a mapper that writes every integration event as a text */
        $mapper = Mapper::create()->withMapping(type: IntegrationEvent::class, mapping: Codec::from(
            decode: static fn(string $note): ParcelNoted => new ParcelNoted(note: $note),
            encode: static fn(IntegrationEvent $event): string => $event::class
        ));

        /** @When the event is serialized with that mapper */
        $payload = new PayloadSerializerReflection()->withMapper(mapper: $mapper)->serialize(record: $record);

        /** @Then the event is an object keyed by property name */
        self::assertSame('{"note":null}', $payload->toJson());
    }

    public function testSerializeWhenMapperHasASubtypeForTheEventThenItsFieldIsAdded(): void
    {
        /** @Given an integration event whose only property is null */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new ParcelNoted(note: null)
        );

        /** @And a mapper that tells the integration events apart by a field */
        $mapper = Mapper::create()->withMapping(
            type: IntegrationEvent::class,
            mapping: Subtype::from(cases: ['parcel_noted' => ParcelNoted::class], field: 'type', default: null)
        );

        /** @When the event is serialized with that mapper */
        $payload = new PayloadSerializerReflection()->withMapper(mapper: $mapper)->serialize(record: $record);

        /** @Then the event has its properties and that field */
        self::assertSame('{"note":null,"type":"parcel_noted"}', $payload->toJson());
    }

    public function testSerializeWhenPreservingMicrosecondsThenInstantAndPeriodKeepThem(): void
    {
        /** @Given an integration event with an instant and a period */
        $record = IntegrationEventRecord::from(
            eventRecord: EventRecordFactory::create(event: new OrderPlaced(), aggregateType: 'Order'),
            integrationEvent: new SubscriptionRenewed(
                term: Period::from(
                    from: Instant::fromString(value: '2026-02-13T08:49:44.931408+00:00'),
                    to: Instant::fromString(value: '2026-03-13T08:49:44.500000+00:00')
                ),
                renewedAt: Instant::fromString(value: '2026-02-13T08:49:44.931408+00:00')
            )
        );

        /** @When the event is serialized by a serializer that keeps the microseconds */
        $payload = new PayloadSerializerReflection()->preservingMicroseconds()->serialize(record: $record);

        /** @Then both keep their six digits */
        self::assertSame(
            [
                'term'      => [
                    'from' => '2026-02-13T08:49:44.931408+00:00',
                    'to'   => '2026-03-13T08:49:44.500000+00:00'
                ],
                'renewedAt' => '2026-02-13T08:49:44.931408+00:00'
            ],
            json_decode($payload->toJson(), true)
        );
    }
}
