<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;

enum OccurredAtExpression: string
{
    case WITH_OFFSET = ':occurredAt';
    case WITHOUT_OFFSET = "CONVERT_TZ(LEFT(:occurredAt, 26), '+00:00', @@session.time_zone)";

    public static function acceptedBy(AbstractPlatform $platform): OccurredAtExpression
    {
        return $platform instanceof MariaDBPlatform ? self::WITHOUT_OFFSET : self::WITH_OFFSET;
    }
}
