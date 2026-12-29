<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Serialization;

use JsonException;
use TinyBlocks\Outbox\Exceptions\InvalidPayloadJson;
use TinyBlocks\Outbox\Internal\EventSerializer;

/**
 * The JSON text of an event, as it is stored in the outbox.
 */
final readonly class SerializedPayload
{
    private const string EMPTY_OBJECT = '{}';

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
     * <p>An empty array is written as <code>{}</code>.</p>
     *
     * @param array<int|string, mixed> $payload The associative array to encode as the serialized payload.
     * @return SerializedPayload The serialized payload with the JSON-encoded representation.
     * @throws InvalidPayloadJson If the array cannot be encoded as JSON.
     */
    public static function fromArray(array $payload): SerializedPayload
    {
        try {
            $json = $payload === [] ? self::EMPTY_OBJECT : json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw InvalidPayloadJson::forEncodingFailure(cause: $exception);
        }

        return new SerializedPayload(payload: $json);
    }

    /**
     * Creates a SerializedPayload from an event object by mapping its declared properties.
     *
     * <p>The payload is always a JSON object keyed by property name, and an event without properties is
     * written as <code>{}</code>. Every declared property that has a value is written, whatever its visibility,
     * except those marked with <code>TinyBlocks\Mapper\Transient</code>.</p>
     *
     * <p>Delegates to <code>tiny-blocks/mapper</code>, which resolves scalars, nested value objects,
     * backed and pure enums, and date-times. A nested value object with a single property is written as its
     * inner value. A native date is written in seconds, and <code>PayloadSerializerReflection</code> can keep
     * its microseconds.</p>
     *
     * <p>A UUID of <code>tiny-blocks/uuid</code> is written as its text, and a <code>DateInterval</code> as an ISO 8601
     * duration, such as <code>P1DT2H</code>. An interval that depends on the day of the week, such as
     * <code>next Monday</code>, keeps its own text.</p>
     *
     * @param object $event The event whose declared properties become the payload.
     * @return SerializedPayload The serialized payload with the JSON-encoded representation.
     * @throws InvalidPayloadJson If the event contains itself, or cannot be encoded as JSON.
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
