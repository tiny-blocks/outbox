<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Unit;

use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use TinyBlocks\Outbox\Exceptions\EventAlreadyProcessed;
use TinyBlocks\Outbox\InMemoryInboxRepository;

final class InMemoryInboxRepositoryTest extends TestCase
{
    public function testRegisterWhenEventIsRepeatedThenEventAlreadyProcessed(): void
    {
        /** @Given an inbox */
        $inbox = InMemoryInboxRepository::create();

        /** @And an event that was already registered */
        $inbox->register(eventId: 'evt_1', producer: 'payment', eventType: 'PaymentConfirmed');

        /** @Then an exception that names the event and its producer is thrown */
        $this->expectException(EventAlreadyProcessed::class);
        $this->expectExceptionMessage('Event with id <evt_1> from producer <payment> was already processed.');

        /** @When registering it again */
        $inbox->register(eventId: 'evt_1', producer: 'payment', eventType: 'PaymentConfirmed');
    }

    #[DoesNotPerformAssertions]
    public function testRegisterWhenOnlyTheIdOrTheProducerIsTheSameThenNothingIsThrown(): void
    {
        /** @Given an inbox */
        $inbox = InMemoryInboxRepository::create();

        /** @And a registered event */
        $inbox->register(eventId: 'evt_1', producer: 'payment', eventType: 'PaymentConfirmed');

        /** @And another event of the same producer */
        $inbox->register(eventId: 'evt_2', producer: 'payment', eventType: 'PaymentConfirmed');

        /** @When registering the same id from another producer */
        $inbox->register(eventId: 'evt_1', producer: 'schedule', eventType: 'PaymentConfirmed');

        /** @Then no exception is thrown */
    }
}
