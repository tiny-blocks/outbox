<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Exceptions;

use RuntimeException;
use Stringable;
use Throwable;
use TinyBlocks\Uuid\Uuid;

/**
 * Raised when the outbox already has an event with the same version of the aggregate.
 *
 * <p>The records of one aggregate are inserted together, so the database refuses all of them at once.
 * <code>$aggregateVersion</code> is then the first version of those records, which is the repeated one when another
 * process loaded the same version of the aggregate. The message names the first and the last version, and the previous
 * exception has the message of the database, which may cut the repeated values short.</p>
 */
final class DuplicateAggregateVersion extends RuntimeException
{
    private function __construct(
        ?Throwable $previous,
        public readonly mixed $aggregateId,
        public readonly string $aggregateType,
        public readonly int $aggregateVersion,
        int $lastAggregateVersion
    ) {
        $identity = match (true) {
            $aggregateId instanceof Uuid                                  => $aggregateId->toString(),
            is_scalar($aggregateId) || $aggregateId instanceof Stringable => $aggregateId,
            default                                                       => json_encode($aggregateId)
        };
        $template = $aggregateVersion === $lastAggregateVersion
            ? 'Duplicate aggregate version for <%s/%s> at aggregate version <%d>.'
            : 'Duplicate aggregate version for <%s/%s> between aggregate versions <%d> and <%d>.';

        parent::__construct(
            message: sprintf($template, $aggregateType, $identity, $aggregateVersion, $lastAggregateVersion),
            previous: $previous
        );
    }

    /**
     * Creates a DuplicateAggregateVersion from the conflicting aggregate identity and version.
     *
     * @param Throwable|null $previous The driver-level violation that triggered the failure, or null.
     * @param mixed $aggregateId The identifier of the aggregate whose version collided.
     * @param string $aggregateType The short class name of the aggregate.
     * @param int $aggregateVersion The aggregate version that collided with an existing record.
     * @return DuplicateAggregateVersion The created instance.
     */
    public static function forRecord(
        ?Throwable $previous,
        mixed $aggregateId,
        string $aggregateType,
        int $aggregateVersion
    ): DuplicateAggregateVersion {
        return new DuplicateAggregateVersion(
            previous: $previous,
            aggregateId: $aggregateId,
            aggregateType: $aggregateType,
            aggregateVersion: $aggregateVersion,
            lastAggregateVersion: $aggregateVersion
        );
    }

    /**
     * Creates a DuplicateAggregateVersion from the versions of an aggregate that were refused together.
     *
     * @param Throwable|null $previous The driver-level violation that triggered the failure, or null.
     * @param mixed $aggregateId The identifier of the aggregate whose version collided.
     * @param string $aggregateType The short class name of the aggregate.
     * @param int $firstAggregateVersion The version of the first refused record.
     * @param int $lastAggregateVersion The version of the last refused record.
     * @return DuplicateAggregateVersion The created instance.
     */
    public static function forRecords(
        ?Throwable $previous,
        mixed $aggregateId,
        string $aggregateType,
        int $firstAggregateVersion,
        int $lastAggregateVersion
    ): DuplicateAggregateVersion {
        return new DuplicateAggregateVersion(
            previous: $previous,
            aggregateId: $aggregateId,
            aggregateType: $aggregateType,
            aggregateVersion: $firstAggregateVersion,
            lastAggregateVersion: $lastAggregateVersion
        );
    }
}
