<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AccountAccess;
use App\Services\LeaverService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every panel request, the background ones of an open page included: a
 * session whose account may no longer be used ends here and now. A session
 * also ends some hours after the sign-in, however long the page stays open,
 * so that Keycloak is asked about the person again.
 */
class EnsureAccountOpen
{
    public const SIGNED_IN_AT = 'signed_in_at';

    public function __construct(private AccountAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return $next($request);
        }

        if (! $this->access->mayEnter($user)) {
            rescue(fn () => app(LeaverService::class)->refreshAccount($user));

            return $this->end($request, __('ui.access_ended'));
        }

        if ($request->hasSession()) {
            $since = (int) $request->session()->get(self::SIGNED_IN_AT, 0);

            if ($since === 0) {
                $request->session()->put(self::SIGNED_IN_AT, now()->timestamp);
            } elseif ($since < now()->subHours(max(1, (int) config('session.max_hours')))->timestamp) {
                return $this->end($request, __('ui.session_max_reached'));
            }
        }

        return $next($request);
    }

    private function end(Request $request, string $message): Response
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        // An open page asks to reload on 419 (filament.session-expired).
        if ($request->hasHeader('X-Livewire') || $request->expectsJson()) {
            return response()->json(['message' => $message], 419);
        }

        return redirect()->route('login')->withErrors(['username' => $message]);
    }
}
