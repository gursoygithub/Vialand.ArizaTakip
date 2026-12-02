<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A personnel message that can never be processed (broken JSON, missing
 * ids). It is set aside instead of blocking the partition.
 */
class InvalidPersonnelMessageException extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
