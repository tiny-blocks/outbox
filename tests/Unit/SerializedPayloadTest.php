<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Unit;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Test\TinyBlocks\Outbox\Models\CartReviewed;
use Test\TinyBlocks\Outbox\Models\Category;
use Test\TinyBlocks\Outbox\Models\CategoryMoved;
use Test\TinyBlocks\Outbox\Models\CustomerRegistered;
use Test\TinyBlocks\Outbox\Models\DeliveryScheduled;
use Test\TinyBlocks\Outbox\Models\InventoryReserved;
use Test\TinyBlocks\Outbox\Models\Money;
use Test\TinyBlocks\Outbox\Models\OrderPlaced;
use Test\TinyBlocks\Outbox\Models\PlanSubscribed;
use Test\TinyBlocks\Outbox\Models\PriceChanged;
use Test\TinyBlocks\Outbox\Models\ProductDescribed;
use Test\TinyBlocks\Outbox\Models\ProductReserved;
use Test\TinyBlocks\Outbox\Models\ProductSheet;
use TinyBlocks\Mapper\Exceptions\UnmappableSource;
use TinyBlocks\Outbox\Exceptions\InvalidPayloadJson;
use TinyBlocks\Outbox\Serialization\SerializedPayload;
use Uri\Rfc3986\Uri;
use Uri\WhatWg\Url;

final class SerializedPayloadTest extends TestCase
{
    public function testFromArrayWhenEmptyThenEmptyObject(): void
    {
        /** @Given an event payload without fields */
        $payload = [];

        /** @When the payload is serialized from the array */
        $actual = SerializedPayload::fromArray(payload: $payload);

        /** @Then it is an empty object, as the one of an event without properties */
        self::assertSame('{}', $actual->toJson());
    }

    public function testFromEventWhenUuidThenItsTextIsWritten(): void
    {
        /** @Given an event with a UUID */
        $event = new ProductReserved(
            quantity: 2,
            productId: Uuid::fromString('0190b9a4-7a2c-7000-8000-000000000001')
        );

        /** @When the payload is created from the event */
        $payload = SerializedPayload::fromEvent(event: $event);

        /** @Then the UUID is a text */
        self::assertSame('{"quantity":2,"productId":"0190b9a4-7a2c-7000-8000-000000000001"}', $payload->toJson());
    }

    public function testFromEventWhenNoPropertiesThenEmptyObject(): void
    {
        /** @Given an event without properties */
        $event = new OrderPlaced();

        /** @When the payload is created from the event */
        $payload = SerializedPayload::fromEvent(event: $event);

        /** @Then it is an empty object */
        self::assertSame('{}', $payload->toJson());
    }

    #[DataProvider('nativeObjectDataProvider')]
    public function testFromEventWhenObjectHoldsDataThenItIsKept(object|array $attribute, string $expected): void
    {
        /** @Given an event with an object whose data is not in declared properties */
        $event = new ProductDescribed(attribute: $attribute);

        /** @When the payload is created from the event */
        $payload = SerializedPayload::fromEvent(event: $event);

        /** @Then the data of the object is written */
        self::assertSame(sprintf('{"attribute":%s}', $expected), $payload->toJson());
    }

    #[DataProvider('dateIntervalDataProvider')]
    public function testFromEventWhenDateIntervalThenIso8601Duration(DateInterval $term, string $expected): void
    {
        /** @Given an event with a date interval */
        $event = new PlanSubscribed(term: $term);

        /** @When the payload is created from the event */
        $payload = SerializedPayload::fromEvent(event: $event);

        /** @Then the interval is an ISO 8601 duration */
        self::assertSame(sprintf('{"term":"%s"}', $expected), $payload->toJson());
    }

    public function testFromEventWhenManyPropertiesThenAllAreWritten(): void
    {
        /** @Given an event with two properties */
        $event = new InventoryReserved(sku: 'SKU-1', quantity: 3);

        /** @When the payload is created from the event */
        $payload = SerializedPayload::fromEvent(event: $event);

        /** @Then both are keyed by name, in the declared order */
        self::assertSame('{"sku":"SKU-1","quantity":3}', $payload->toJson());
    }

    public function testFromEventWhenOneValueObjectThenItsNameIsKept(): void
    {
        /** @Given an event whose only property is a value object */
        $event = new PriceChanged(price: new Money(cents: 1050, currency: 'BRL'));

        /** @When the payload is created from the event */
        $payload = SerializedPayload::fromEvent(event: $event);

        /** @Then the value object is under the name of the property */
        self::assertSame('{"price":{"cents":1050,"currency":"BRL"}}', $payload->toJson());
    }

    public function testFromEventWhenOneListPropertyThenItsNameIsKept(): void
    {
        /** @Given an event whose only property is a list */
        $event = new CartReviewed(skus: ['SKU-1', 'SKU-2']);

        /** @When the payload is created from the event */
        $payload = SerializedPayload::fromEvent(event: $event);

        /** @Then the list is under the name of the property */
        self::assertSame('{"skus":["SKU-1","SKU-2"]}', $payload->toJson());
    }

    public function testFromEventWhenPropertyWasNeverSetThenItIsLeftOut(): void
    {
        /** @Given an event with a property that was never set */
        $event = new DeliveryScheduled(parcel: 'PARCEL-1');

        /** @When the payload is created from the event */
        $payload = SerializedPayload::fromEvent(event: $event);

        /** @Then only the property that has a value is written */
        self::assertSame('{"parcel":"PARCEL-1"}', $payload->toJson());
    }

    public function testFromArrayWhenPayloadIsEncodableThenJsonIsProduced(): void
    {
        /** @Given an associative array describing an event payload */
        $payload = ['orderId' => 'ORDER-1', 'total' => 100];

        /** @When the payload is serialized from the array */
        $actual = SerializedPayload::fromArray(payload: $payload);

        /** @Then the JSON representation carries the array contents */
        self::assertSame('{"orderId":"ORDER-1","total":100}', $actual->toJson());
    }

    public function testFromEventWhenUuidWasReadBeforeThenItsTextIsWritten(): void
    {
        /** @Given a UUID */
        $productId = Uuid::fromString('0190b9a4-7a2c-7000-8000-000000000001');

        /** @And its bytes are already read */
        $productId->getFields();

        /** @When the payload is created from an event that has it */
        $payload = SerializedPayload::fromEvent(event: new ProductReserved(quantity: 2, productId: $productId));

        /** @Then the UUID is a text */
        self::assertSame('{"quantity":2,"productId":"0190b9a4-7a2c-7000-8000-000000000001"}', $payload->toJson());
    }

    public function testFromWhenPayloadIsNotJsonThenTheMessageHidesItsContent(): void
    {
        /** @Given a malformed payload that carries personal data */
        $payload = '{"document":"123.456.789-00",';

        /** @Then an exception that tells the size and the reason, without the content, is thrown */
        $this->expectException(InvalidPayloadJson::class);
        $this->expectExceptionMessageMatches('/\APayload of <29> bytes is not valid JSON: Syntax error/');

        /** @When the payload is created from the text */
        SerializedPayload::from(payload: $payload);
    }

    public function testFromArrayWhenPayloadIsNotEncodableThenInvalidPayloadJson(): void
    {
        /** @Given an array carrying a malformed UTF-8 string */
        $payload = ['reason' => "\xB1\x31"];

        /** @Then an InvalidPayloadJson is expected */
        $this->expectException(InvalidPayloadJson::class);

        /** @When the payload is serialized from the array */
        SerializedPayload::fromArray(payload: $payload);
    }

    public function testFromEventWhenAnObjectContainsItselfThenInvalidPayloadJson(): void
    {
        /** @Given a category */
        $category = new Category(name: 'Books');

        /** @And it is its own parent */
        $category->parent = $category;

        /** @Then an exception that names the event, without a value of it, is thrown */
        $this->expectException(InvalidPayloadJson::class);
        $this->expectExceptionMessageIs(sprintf(
            'Event <%s> could not be written: an object in it contains itself, or the mapper refused a value.',
            CategoryMoved::class
        ));

        /** @When the payload is created from an event that has the category */
        SerializedPayload::fromEvent(event: new CategoryMoved(category: $category));
    }

    #[DataProvider('weekdayIntervalDataProvider')]
    public function testFromEventWhenIntervalDependsOnTheWeekdayThenItsTextIsKept(string $term): void
    {
        /** @Given an event with an interval whose length depends on the day of the week */
        $event = new PlanSubscribed(term: DateInterval::createFromDateString($term));

        /** @When the payload is created from the event */
        $payload = SerializedPayload::fromEvent(event: $event);

        /** @Then the text of the interval is kept, because no duration is equal to it */
        self::assertSame(sprintf('{"term":"%s"}', $term), $payload->toJson());
    }

    public function testFromEventWhenPrivatePropertyThenItIsWrittenUnlessTransient(): void
    {
        /** @Given an event with a public, a private and a transient property */
        $event = new CustomerRegistered(name: 'Ana', segment: 'retail', document: '123');

        /** @When the payload is created from the event */
        $payload = SerializedPayload::fromEvent(event: $event);

        /** @Then only the transient property is left out */
        self::assertSame('{"name":"Ana","segment":"retail"}', $payload->toJson());
    }

    public function testFromEventWhenAnObjectContainsItselfThenTheFailureOfTheMapperIsKept(): void
    {
        /** @Given a category */
        $category = new Category(name: 'Books');

        /** @And it is its own parent */
        $category->parent = $category;

        try {
            /** @When the payload is created from an event that has the category */
            SerializedPayload::fromEvent(event: new CategoryMoved(category: $category));
        } catch (InvalidPayloadJson $exception) {
            /** @Then the previous exception is the one of the mapper */
            self::assertInstanceOf(UnmappableSource::class, $exception->getPrevious());
        }
    }

    public static function dateIntervalDataProvider(): array
    {
        $start = new DateTimeImmutable('2026-01-31T10:00:00+00:00');
        $extended = $start->diff(new DateTimeImmutable('2026-02-01T10:00:00+00:00'));
        $extended->d = 5;

        return [
            'Zero'                   => ['term' => new DateInterval('PT0S'), 'expected' => 'PT0S'],
            'Only days'              => ['term' => new DateInterval('P10D'), 'expected' => 'P10D'],
            'Only hours'             => ['term' => new DateInterval('PT20H'), 'expected' => 'PT20H'],
            'Changed difference'     => ['term' => $extended, 'expected' => 'P5D'],
            'Every unit'             => [
                'term'     => new DateInterval('P1Y2M3DT4H5M6S'),
                'expected' => 'P1Y2M3DT4H5M6S'
            ],
            'Only seconds'           => ['term' => new DateInterval('PT30S'), 'expected' => 'PT30S'],
            'Months and minutes'     => ['term' => new DateInterval('P1MT1M'), 'expected' => 'P1MT1M'],
            'Months from a text'     => [
                'term'     => DateInterval::createFromDateString('2 months'),
                'expected' => 'P2M'
            ],
            'Negative from a text'   => [
                'term'     => DateInterval::createFromDateString('-1 second -500 msec'),
                'expected' => 'PT-1.5S'
            ],
            'Difference of days'     => [
                'term'     => $start->diff(new DateTimeImmutable('2026-02-01T11:00:00.000250+00:00')),
                'expected' => 'P1DT1H0.00025S'
            ],
            'Difference of years'    => [
                'term'     => $start->diff(new DateTimeImmutable('2028-01-31T10:00:00+00:00')),
                'expected' => 'P730D'
            ],
            'Difference of months'   => [
                'term'     => $start->diff(new DateTimeImmutable('2026-03-31T10:00:00+00:00')),
                'expected' => 'P59D'
            ],
            'Difference to the past' => [
                'term'     => $start->diff(new DateTimeImmutable('2026-01-30T09:59:59.500000+00:00')),
                'expected' => '-P1DT0.5S'
            ]
        ];
    }

    public static function nativeObjectDataProvider(): array
    {
        return [
            'Time zone'            => [
                'attribute' => new DateTimeZone('America/Sao_Paulo'),
                'expected'  => '"America\/Sao_Paulo"'
            ],
            'WHATWG URL'           => [
                'attribute' => new Url('https://example.com/a'),
                'expected'  => '"https:\/\/example.com\/a"'
            ],
            'RFC 3986 URI'         => [
                'attribute' => new Uri('https://example.com/%7Ea'),
                'expected'  => '"https:\/\/example.com\/%7Ea"'
            ],
            'Standard object'      => [
                'attribute' => (object) ['sku' => 'A1', 'price' => (object) ['cents' => 100]],
                'expected'  => '{"sku":"A1","price":{"cents":100}}'
            ],
            'Dynamic property'     => [
                'attribute' => new ProductSheet(sku: 'A1', quantity: 2),
                'expected'  => '{"sku":"A1","quantity":2}'
            ],
            'List of decoded JSON' => [
                'attribute' => json_decode('[{"sku":"A1","price":{"cents":100}}]'),
                'expected'  => '[{"sku":"A1","price":{"cents":100}}]'
            ]
        ];
    }

    public static function weekdayIntervalDataProvider(): array
    {
        return [
            'A day of the week' => ['term' => 'next Monday'],
            'Working days'      => ['term' => '2 weekdays'],
            'Next week'         => ['term' => 'next week']
        ];
    }
}
