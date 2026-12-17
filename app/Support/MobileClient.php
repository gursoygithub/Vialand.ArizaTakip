<?php

namespace App\Support;

use App\Services\TicketActionRules;
use Illuminate\Http\Request;

/**
 * What the calling app says it knows (header X-Client-Features). An app
 * that was not updated after 17.12.2026 says nothing: it gets the steps,
 * statuses and rules it was built for, so it never meets something it
 * cannot show.
 */
class MobileClient
{
    public static function knowsStepsV2(?Request $request = null): bool
    {
        $request ??= request();

        return str_contains((string) $request->header('X-Client-Features'), TicketActionRules::CLIENT_FEATURE_STEPS_V2);
    }
}
