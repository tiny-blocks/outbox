<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use Doctrine\DBAL\ParameterType;
use TinyBlocks\Outbox\Schema\IdentityColumn;

/**
 * Identity column of the library, which stores the text of an identity.
 */
interface BuiltInIdentityColumn extends IdentityColumn
{
    /**
     * Returns the type that binds the converted value to the statement.
     *
     * @return ParameterType The type of the parameter.
     */
    public function parameterType(): ParameterType;
}
