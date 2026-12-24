<?php

namespace App\Http\Middleware;

use App\Exceptions\MobileAuthException;
use App\Services\MobileAccountService;
use App\Services\MobileTokenService;
use App\Services\UserPresence;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mobile API requests: "Authorization: Bearer <GYS mobile token>". The token
 * is verified, the TC inside it decrypted and the person's panel account
 * signed in for this request only (no session). Failures answer 401/403
 * and are logged with the reason, never with the token or the TC.
 */
class AuthenticateMobileUser
{
    public function __construct(
        private MobileTokenService $tokens,
        private MobileAccountService $accounts,
        private UserPresence $presence,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! MobileTokenService::configured()) {
            return new JsonResponse(['message' => __('ui.mobile_api_disabled'), 'code' => 'api_disabled'], 503);
        }

        try {
            $identity = $this->tokens->identity($request->bearerToken());
            $user = $this->accounts->userFor($identity['tc'], $identity['email']);
        } catch (MobileAuthException $exception) {
            Log::warning('Mobil API isteği reddedildi.', ['reason' => $exception->reason, 'ip' => $request->ip(), 'path' => $request->path()]);

            return new JsonResponse(['message' => $exception->getMessage(), 'code' => $exception->reason], $exception->status);
        }

        Auth::shouldUse('web');
        Auth::guard('web')->setUser($user);
        $request->setUserResolver(fn () => $user);

        $this->presence->seen($user, UserPresence::MOBILE);

        return $next($request);
    }
}
