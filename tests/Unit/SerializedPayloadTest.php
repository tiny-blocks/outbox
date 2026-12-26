<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Unit;

use PHPUnit\Framework\TestCase;
use Test\TinyBlocks\Outbox\Models\CartReviewed;
use Test\TinyBlocks\Outbox\Models\CustomerRegistered;
use Test\TinyBlocks\Outbox\Models\InventoryReserved;
use Test\TinyBlocks\Outbox\Models\Money;
use Test\TinyBlocks\Outbox\Models\OrderPlaced;
use Test\TinyBlocks\Outbox\Models\PriceChanged;
use TinyBlocks\Outbox\Exceptions\InvalidPayloadJson;
use TinyBlocks\Outbox\Serialization\SerializedPayload;

final class SerializedPayloadTest extends TestCase
{
    public function testFromEventWhenNoPropertiesThenEmptyObject(): void
    {
        /** @Given an event without properties */
        $event = new OrderPlaced();

        /** @When the payload is created from the event */
        $payload = SerializedPayload::fromEvent(event: $event);

        /** @Then it is an empty object */
        self::assertSame('{}', $payload->toJson());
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

    public function testFromArrayWhenPayloadIsEncodableThenJsonIsProduced(): void
    {
        /** @Given an associative array describing an event payload */
        $payload = ['orderId' => 'ORDER-1', 'total' => 100];

        /** @When the payload is serialized from the array */
        $actual = SerializedPayload::fromArray(payload: $payload);

        /** @Then the JSON representation carries the array contents */
        self::assertSame('{"orderId":"ORDER-1","total":100}', $actual->toJson());
    }

    public function testFromWhenPayloadIsNotJsonThenTheMessageHidesItsContent(): void
    {
        /** @Given a malformed payload that carries personal data */
        $payload = '{"document":"123.456.789-00",';

        /** @Then an exception that tells the size and the reason, without the content, is thrown */
        $this->expectException(InvalidPayloadJson::class);
        $this->expectExceptionMessageMatches('/\APayload of <29> bytes is not valid JSON: Syntax error\.\z/');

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

    public function testFromEventWhenPrivatePropertyThenItIsWrittenUnlessTransient(): void
    {
        /** @Given an event with a public, a private and a transient property */
        $event = new CustomerRegistered(name: 'Ana', segment: 'retail', document: '123');

        /** @When the payload is created from the event */
        $payload = SerializedPayload::fromEvent(event: $event);

        /** @Then only the transient property is left out */
        self::assertSame('{"name":"Ana","segment":"retail"}', $payload->toJson());
    }
}
