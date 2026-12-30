<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Doctrine\DBAL\ParameterType;
use TinyBlocks\Outbox\Schema\IdentityColumn;

final readonly class IdentityBinding
{
    private function __construct(
        public ParameterType $type,
        public string $value,
        private IdentityColumn $column
    ) {
    }

    public static function of(mixed $value, IdentityColumn $column): IdentityBinding
    {
        return new IdentityBinding(
            type: $column instanceof BuiltInIdentityColumn ? $column->parameterType() : ParameterType::STRING,
            value: $column->convert($value),
            column: $column
        );
    }

    public function equals(IdentityBinding $other): bool
    {
        return $this->value === $other->value;
    }

    public function sortsAfter(IdentityBinding $other): bool
    {
        return $this->column instanceof BuiltInIdentityColumn && strcmp($this->value, $other->value) > 0;
    }
}
