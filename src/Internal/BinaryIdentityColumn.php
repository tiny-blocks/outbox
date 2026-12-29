<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Doctrine\DBAL\ParameterType;
use TinyBlocks\Outbox\Exceptions\IdentityIsNotUuid;
use TinyBlocks\Uuid\AnyUuid;
use TinyBlocks\Uuid\Exceptions\InvalidUuid;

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
        try {
            return AnyUuid::fromString(value: (string)$identityValue)->toBytes();
        } catch (InvalidUuid $exception) {
            throw IdentityIsNotUuid::forColumn(name: $this->name, previous: $exception);
        }
    }

    public function parameterType(): ParameterType
    {
        return ParameterType::BINARY;
    }
}
