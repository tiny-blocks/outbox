<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Unit;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;
use TinyBlocks\Outbox\Exceptions\DuplicateOutboxEvent;
use TinyBlocks\Uuid\AnyUuid;

final class DuplicateOutboxEventTest extends TestCase
{
    public function testForRecordThenTheMessageNamesTheEvent(): void
    {
        /** @Given a violation reported by the database */
        $violation = new UniqueConstraintViolationException(new DriverExceptionStub('duplicate key'), null);

        /** @When the exception is created for one event */
        $exception = DuplicateOutboxEvent::forRecord(eventId: 42, previous: $violation);

        /** @Then the message names it */
        self::assertSame('Event with id <42> already exists in outbox.', $exception->getMessage());

        /** @And the violation is kept */
        self::assertSame($violation, $exception->getPrevious());
    }

    public function testForRecordWhenIdIsAUuidThenTheMessageHasItsText(): void
    {
        /** @Given the identifier of a record */
        $eventId = AnyUuid::fromString(value: '550e8400-e29b-41d4-a716-446655440000');

        /** @And a violation reported by the database */
        $violation = new UniqueConstraintViolationException(new DriverExceptionStub('duplicate key'), null);

        /** @When the exception is created for it */
        $exception = DuplicateOutboxEvent::forRecord(eventId: $eventId, previous: $violation);

        /** @Then the message has its text */
        self::assertSame(
            'Event with id <550e8400-e29b-41d4-a716-446655440000> already exists in outbox.',
            $exception->getMessage()
        );
    }
}
