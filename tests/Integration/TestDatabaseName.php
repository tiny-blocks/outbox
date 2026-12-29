<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Integration;

use TinyBlocks\EnvironmentVariable\EnvironmentVariable;

final readonly class TestDatabaseName
{
    private function __construct()
    {
    }

    public static function ofThisProcess(): string
    {
        $template = '%s_%s';

        return sprintf(
            $template,
            EnvironmentVariable::from(name: 'DATABASE_NAME')->toString(),
            EnvironmentVariable::fromOrDefault(name: 'TEST_TOKEN', defaultValueIfNotFound: '0')->toString()
        );
    }
}
