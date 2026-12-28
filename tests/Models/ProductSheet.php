<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Models;

use AllowDynamicProperties;

#[AllowDynamicProperties]
final class ProductSheet
{
    public function __construct(public readonly string $sku, int ...$measures)
    {
        foreach ($measures as $name => $measure) {
            $this->{$name} = $measure;
        }
    }
}
