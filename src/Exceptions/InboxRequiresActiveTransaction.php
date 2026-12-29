<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Exceptions;

use RuntimeException;

/**
 * Raised when an event is registered without an open transaction.
 */
final class InboxRequiresActiveTransaction extends RuntimeException
{
    /**
     * Creates an InboxRequiresActiveTransaction signaling that no transaction was open when register was called.
     *
     * @return InboxRequiresActiveTransaction The created instance.
     */
    public static function asMissing(): InboxRequiresActiveTransaction
    {
        return new InboxRequiresActiveTransaction(
            message: 'register() must be called within an active transaction.'
        );
    }
}
