<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use TinyBlocks\BuildingBlocks\Entity\SingleIdentity;
use TinyBlocks\BuildingBlocks\Entity\SingleIdentityBehavior;
use TinyBlocks\BuildingBlocks\Uuid;

final readonly class PaymentId implements SingleIdentity
{
    use SingleIdentityBehavior;

    public function __construct(public Uuid $value)
    {
    }
}
