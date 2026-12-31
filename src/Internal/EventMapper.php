<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use DateInterval;
use TinyBlocks\Mapper\Codec;
use TinyBlocks\Mapper\Mapper;
use TinyBlocks\Mapper\Structured;
use TinyBlocks\Time\CalendarInterval;

final readonly class EventMapper
{
    private function __construct(private Mapper $mapper)
    {
    }

    public static function from(Mapper $mapper): EventMapper
    {
        if ($mapper->hasMapping(type: DateInterval::class)) {
            return new EventMapper(mapper: $mapper);
        }

        return new EventMapper(mapper: $mapper->withMapping(type: DateInterval::class, mapping: Codec::from(
            decode: static fn(string $duration): DateInterval => new DateInterval(duration: $duration),
            encode: static fn(DateInterval $interval): string => CalendarInterval::fromDateInterval(
                interval: $interval
            )->toString()
        )));
    }

    public function forEvent(object $event): Mapper
    {
        return $this->mapper->withMapping(type: $event::class, mapping: Structured::create());
    }
}
