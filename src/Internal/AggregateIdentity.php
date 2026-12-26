<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Stringable;
use TinyBlocks\BuildingBlocks\Entity\Identity;
use TinyBlocks\BuildingBlocks\Uuid;
use TinyBlocks\Outbox\Exceptions\UnsupportedAggregateIdentity;
use TinyBlocks\Outbox\Schema\IdentityColumn;

final readonly class AggregateIdentity
{
    private function __construct(public mixed $value)
    {
    }

    public static function from(IdentityColumn $column, Identity $identity, string $aggregateType): AggregateIdentity
    {
        $value = $identity->identityValue();

        return match (true) {
            !$column instanceof BuiltInIdentityColumn         => new AggregateIdentity(value: $value),
            $value instanceof Uuid                            => new AggregateIdentity(value: $value->toString()),
            is_scalar($value) || $value instanceof Stringable => new AggregateIdentity(value: $value),
            default                                           => throw UnsupportedAggregateIdentity::forAggregate(
                valueType: get_debug_type($value),
                aggregateType: $aggregateType
            )
        };
    }
}
