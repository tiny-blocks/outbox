<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use TinyBlocks\Mapper\Configuration;
use TinyBlocks\Mapper\Mapper;
use TinyBlocks\Mapper\Structured;
use TinyBlocks\Outbox\Serialization\SerializedPayload;

final class EventSerializer
{
    private const string EMPTY_OBJECT = '{}';

    private array $mappers = [];

    private function __construct(private readonly Configuration $configuration)
    {
    }

    public static function default(): EventSerializer
    {
        return new EventSerializer(configuration: Configuration::default());
    }

    public static function preservingMicroseconds(): EventSerializer
    {
        return new EventSerializer(configuration: Configuration::default()->preservingMicroseconds());
    }

    public function serialize(object $event): SerializedPayload
    {
        $mapper = $this->mappers[$event::class] ??= Mapper::create()
            ->withMapping(type: $event::class, mapping: Structured::create());
        $properties = $mapper->toArray(source: $event, configuration: $this->configuration);

        return $properties === []
            ? SerializedPayload::from(payload: self::EMPTY_OBJECT)
            : SerializedPayload::fromArray(payload: $properties);
    }
}
