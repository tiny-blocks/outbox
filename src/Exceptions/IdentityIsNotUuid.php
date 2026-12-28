<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Exceptions;

use Ramsey\Uuid\Exception\InvalidUuidStringException;

/**
 * Raised when a binary identity column receives a value that is not a UUID.
 */
final class IdentityIsNotUuid extends InvalidUuidStringException
{
    /**
     * Creates an IdentityIsNotUuid from the column that refused the value.
     *
     * <p>The message names the column and never the value.</p>
     *
     * @param string $name The name of the column.
     * @param InvalidUuidStringException $previous The failure to read the value as a UUID.
     * @return IdentityIsNotUuid The created instance.
     */
    public static function forColumn(string $name, InvalidUuidStringException $previous): IdentityIsNotUuid
    {
        $template = 'Column <%s> stores only UUIDs. Use IdentityColumnType::STRING for any other identity.';

        return new IdentityIsNotUuid(message: sprintf($template, $name), previous: $previous);
    }
}
