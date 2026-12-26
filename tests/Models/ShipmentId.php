<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use Ramsey\Uuid\UuidInterface;
use TinyBlocks\BuildingBlocks\Entity\SingleIdentity;
use TinyBlocks\BuildingBlocks\Entity\SingleIdentityBehavior;

final readonly class ShipmentId implements SingleIdentity
{
    use SingleIdentityBehavior;

    public function __construct(public UuidInterface $value)
    {
    }
}
