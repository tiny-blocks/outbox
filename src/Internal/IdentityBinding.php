<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Doctrine\DBAL\ParameterType;
use TinyBlocks\Outbox\Schema\IdentityColumn;

final readonly class IdentityBinding
{
    private function __construct(public ParameterType $type, public string $value)
    {
    }

    public static function of(mixed $value, IdentityColumn $column): IdentityBinding
    {
        return new IdentityBinding(
            type: $column instanceof BuiltInIdentityColumn ? $column->parameterType() : ParameterType::STRING,
            value: $column->convert(identityValue: $value)
        );
    }
}
