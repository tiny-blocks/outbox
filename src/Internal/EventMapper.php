<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use DateInterval;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use TinyBlocks\Mapper\Codec;
use TinyBlocks\Mapper\Mapper;
use TinyBlocks\Mapper\Structured;

final readonly class EventMapper
{
    private function __construct(private Mapper $mapper)
    {
    }

    public static function from(Mapper $mapper): EventMapper
    {
        $codecs = [
            UuidInterface::class => Codec::from(
                decode: Uuid::fromString(...),
                encode: static fn(UuidInterface $uuid): string => $uuid->toString()
            ),
            DateInterval::class  => Codec::from(
                decode: static fn(string $duration): DateInterval => new DateInterval(duration: $duration),
                encode: static fn(DateInterval $interval): string => Duration::from(interval: $interval)->toText()
            )
        ];

        foreach ($codecs as $type => $codec) {
            $mapper = $mapper->hasMapping(type: $type) ? $mapper : $mapper->withMapping(type: $type, mapping: $codec);
        }

        return new EventMapper(mapper: $mapper);
    }

    public function forEvent(object $event): Mapper
    {
        return $this->mapper->withMapping(type: $event::class, mapping: Structured::create());
    }
}
