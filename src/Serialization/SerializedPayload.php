<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Serialization;

use JsonException;
use TinyBlocks\Outbox\Exceptions\InvalidPayloadJson;
use TinyBlocks\Outbox\Internal\EventSerializer;

final readonly class SerializedPayload
{
    private function __construct(private string $payload)
    {
    }

    /**
     * Creates a SerializedPayload from a raw JSON string.
     *
     * @param string $payload The JSON-encoded payload string.
     * @return SerializedPayload The serialized payload wrapping the validated JSON string.
     * @throws InvalidPayloadJson If the string is not valid JSON.
     */
    public static function from(string $payload): SerializedPayload
    {
        if (!json_validate($payload)) {
            throw InvalidPayloadJson::forPayload(payload: $payload);
        }

        return new SerializedPayload(payload: $payload);
    }

    /**
     * Creates a SerializedPayload from an associative array, encoding it as JSON.
     *
     * @param array<int|string, mixed> $payload The associative array to encode as the serialized payload.
     * @return SerializedPayload The serialized payload with the JSON-encoded representation.
     * @throws InvalidPayloadJson If the array cannot be encoded as JSON.
     */
    public static function fromArray(array $payload): SerializedPayload
    {
        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw InvalidPayloadJson::forEncodingFailure(cause: $exception);
        }

        return new SerializedPayload(payload: $json);
    }

    /**
     * Creates a SerializedPayload from an event object by mapping its declared properties.
     *
     * <p>The payload is always a JSON object keyed by property name, and an event without properties is
     * written as <code>{}</code>. Every declared property is written, whatever its visibility, except those
     * marked with <code>TinyBlocks\Mapper\Transient</code>.</p>
     *
     * <p>Delegates to <code>tiny-blocks/mapper</code>, which resolves scalars, nested value objects,
     * backed and pure enums, and date-times. A nested value object with a single property is written as its
     * inner value. A native date is written in seconds, and <code>PayloadSerializerReflection</code> can keep
     * its microseconds.</p>
     *
     * @param object $event The event whose declared properties become the payload.
     * @return SerializedPayload The serialized payload with the JSON-encoded representation.
     * @throws InvalidPayloadJson If the event cannot be encoded as JSON.
     */
    public static function fromEvent(object $event): SerializedPayload
    {
        return EventSerializer::default()->serialize(event: $event);
    }

    /**
     * Returns the SerializedPayload as its JSON string representation.
     *
     * @return string The JSON-encoded payload.
     */
    public function toJson(): string
    {
        return $this->payload;
    }
}
