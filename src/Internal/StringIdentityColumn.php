<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Doctrine\DBAL\ParameterType;

final readonly class StringIdentityColumn implements BuiltInIdentityColumn
{
    private function __construct(private string $name)
    {
    }

    public static function named(string $name): StringIdentityColumn
    {
        return new StringIdentityColumn(name: $name);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function convert(mixed $identityValue): string
    {
        return (string)$identityValue;
    }

    public function parameterType(): ParameterType
    {
        return ParameterType::STRING;
    }
}
