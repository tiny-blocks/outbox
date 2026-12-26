<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Unit;

use PHPUnit\Framework\TestCase;
use TinyBlocks\Outbox\Exceptions\DuplicateAggregateVersion;

final class DuplicateAggregateVersionTest extends TestCase
{
    public function testForRecordWhenCompoundIdentityThenTheMessageShowsItsFields(): void
    {
        /** @Given the value of a compound identity */
        $aggregateId = ['tenant' => 't-1', 'number' => 7];

        /** @When the exception is created from it */
        $exception = DuplicateAggregateVersion::forRecord(
            previous: null,
            aggregateId: $aggregateId,
            aggregateType: 'Appointment',
            aggregateVersion: 1
        );

        /** @Then the message shows every field */
        self::assertSame(
            'Duplicate aggregate version for <Appointment/{"tenant":"t-1","number":7}> at aggregate version <1>.',
            $exception->getMessage()
        );

        /** @And the identity is kept as it is */
        self::assertSame($aggregateId, $exception->aggregateId);
    }
}
