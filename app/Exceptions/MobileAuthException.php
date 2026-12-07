<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A mobile request that cannot be tied to a person. The reason code goes to
 * the log and to the app; the message is safe to show (no token, no TC).
 */
class MobileAuthException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status = 401)
    {
        parent::__construct(__('ui.mobile_auth_'.$reason));
    }
}
