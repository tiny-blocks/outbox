<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Exceptions;

use RuntimeException;

/**
 * Raised when the identity of an aggregate has no single value that fits the aggregate id column.
 */
final class UnsupportedAggregateIdentity extends RuntimeException
{
    /**
     * Creates an UnsupportedAggregateIdentity from the aggregate type and the type its identity returned.
     *
     * @param string $valueType The type that <code>identityValue()</code> returned.
     * @param string $aggregateType The type name of the aggregate.
     * @return UnsupportedAggregateIdentity The created instance.
     */
    public static function forAggregate(string $valueType, string $aggregateType): UnsupportedAggregateIdentity
    {
        $template = 'Identity of aggregate <%s> must have a scalar, Stringable or Uuid value, got <%s>.';

        return new UnsupportedAggregateIdentity(message: sprintf($template, $aggregateType, $valueType));
    }
}
