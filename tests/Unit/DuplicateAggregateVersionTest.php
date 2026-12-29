<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Unit;

use PHPUnit\Framework\TestCase;
use TinyBlocks\Outbox\Exceptions\DuplicateAggregateVersion;
use TinyBlocks\Uuid\AnyUuid;

final class DuplicateAggregateVersionTest extends TestCase
{
    public function testForRecordWhenIdentityIsAUuidThenTheMessageShowsItsText(): void
    {
        /** @Given the identifier of an aggregate */
        $aggregateId = AnyUuid::fromString(value: '550e8400-e29b-41d4-a716-446655440000');

        /** @When the exception is created from it */
        $exception = DuplicateAggregateVersion::forRecord(
            previous: null,
            aggregateId: $aggregateId,
            aggregateType: 'Order',
            aggregateVersion: 1
        );

        /** @Then the message shows its text */
        self::assertSame(
            'Duplicate aggregate version for <Order/550e8400-e29b-41d4-a716-446655440000> at aggregate version <1>.',
            $exception->getMessage()
        );
    }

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
