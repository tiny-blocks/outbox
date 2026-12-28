<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Exceptions;

use JsonException;
use RuntimeException;
use TinyBlocks\Mapper\Exceptions\MappingFailure;

/**
 * Raised when the payload of an event is not valid JSON, or the event cannot be written as JSON.
 */
final class InvalidPayloadJson extends RuntimeException
{
    /**
     * Creates an InvalidPayloadJson from the payload that failed to validate.
     *
     * <p>The message carries the size of the payload and the reason, never its content, because an event may
     * hold personal data.</p>
     *
     * @param string $payload The raw payload string that is not valid JSON.
     * @return InvalidPayloadJson The created instance.
     */
    public static function forPayload(string $payload): InvalidPayloadJson
    {
        $template = 'Payload of <%d> bytes is not valid JSON: %s.';

        return new InvalidPayloadJson(message: sprintf($template, strlen($payload), json_last_error_msg()));
    }

    /**
     * Creates an InvalidPayloadJson from the failure of the mapper that was reading the event.
     *
     * <p>The message names the class of the event and never a value. The previous exception tells which object of the
     * event was refused.</p>
     *
     * @param MappingFailure $cause The failure raised by the mapper.
     * @param string $eventClass The class of the event.
     * @return InvalidPayloadJson The created instance.
     */
    public static function forMappingFailure(MappingFailure $cause, string $eventClass): InvalidPayloadJson
    {
        $template = 'Event <%s> could not be written: an object in it contains itself, or the mapper refused a value.';

        return new InvalidPayloadJson(message: sprintf($template, $eventClass), previous: $cause);
    }

    /**
     * Creates an InvalidPayloadJson from the failure that prevented encoding the payload as JSON.
     *
     * @param JsonException $cause The native error raised while encoding the payload as JSON.
     * @return InvalidPayloadJson The created instance.
     */
    public static function forEncodingFailure(JsonException $cause): InvalidPayloadJson
    {
        $template = 'Payload could not be encoded as JSON: %s.';

        return new InvalidPayloadJson(message: sprintf($template, $cause->getMessage()), previous: $cause);
    }
}
