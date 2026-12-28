<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use TinyBlocks\Mapper\Configuration;
use TinyBlocks\Mapper\Exceptions\MappingFailure;
use TinyBlocks\Mapper\Mapper;
use TinyBlocks\Outbox\Exceptions\InvalidPayloadJson;
use TinyBlocks\Outbox\Serialization\SerializedPayload;

final class EventSerializer
{
    private static ?EventSerializer $default = null;

    /** @var array<class-string, Mapper> */
    private array $mappers = [];

    private function __construct(private readonly EventMapper $mapper, private readonly Configuration $configuration)
    {
    }

    public static function default(): EventSerializer
    {
        return EventSerializer::$default ??= new EventSerializer(
            mapper: EventMapper::from(mapper: Mapper::create()),
            configuration: Configuration::default()
        );
    }

    public function serialize(object $event): SerializedPayload
    {
        $mapper = $this->mappers[$event::class] ??= $this->mapper->forEvent(event: $event);

        try {
            $properties = $mapper->toArray(source: $event, configuration: $this->configuration);
        } catch (MappingFailure $failure) {
            throw InvalidPayloadJson::forMappingFailure(cause: $failure, eventClass: get_debug_type($event));
        }

        return SerializedPayload::fromArray(payload: $properties);
    }

    public function withMapper(Mapper $mapper): EventSerializer
    {
        return new EventSerializer(mapper: EventMapper::from(mapper: $mapper), configuration: $this->configuration);
    }

    public function omittingNulls(): EventSerializer
    {
        return clone($this, ['configuration' => $this->configuration->omittingNulls()]);
    }

    public function preservingMicroseconds(): EventSerializer
    {
        return clone($this, ['configuration' => $this->configuration->preservingMicroseconds()]);
    }
}
