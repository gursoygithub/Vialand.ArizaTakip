<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\UserPresence;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Panel requests: the signed-in person is here now.
 */
class RecordPresence
{
    public function __construct(private UserPresence $presence) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // After the page: a sign-out in this request leaves nobody to record.
        if (Auth::hasUser() && ($user = Auth::user()) instanceof User) {
            $this->presence->seen($user, UserPresence::PANEL);
        }

        return $response;
    }
}
