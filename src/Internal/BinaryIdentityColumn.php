<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;

final readonly class BinaryIdentityColumn implements BuiltInIdentityColumn
{
    private function __construct(private string $name)
    {
    }

    public static function named(string $name): BinaryIdentityColumn
    {
        return new BinaryIdentityColumn(name: $name);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function convert(mixed $identityValue): string
    {
        return Uuid::fromString(uuid: (string)$identityValue)->getBytes();
    }

    public function parameterType(): ParameterType
    {
        return ParameterType::BINARY;
    }
}
