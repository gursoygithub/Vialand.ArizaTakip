<?php

namespace App\Support;

/**
 * A broken HR message is kept in hr_failed_messages to see what went wrong,
 * not to replay it: every 11-digit number in it (a TC number, also when
 * HR_KAFKA_TC_FIELD names another field) is masked before it is stored.
 */
class HrPayloadMask
{
    public const MASK = '***********';

    public static function mask(?string $payload): ?string
    {
        return $payload === null ? null : preg_replace('/(?<!\d)\d{11}(?!\d)/', self::MASK, $payload);
    }
}
