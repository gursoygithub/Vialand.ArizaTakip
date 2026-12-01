<?php

namespace App\Http\Controllers;

use App\Services\KeycloakLoginService;
use App\Support\KeycloakProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/**
 * Login through Keycloak (OIDC authorization code + PKCE). Off unless
 * KEYCLOAK_ENABLED is set; the SA and LDAP form keeps working beside it.
 */
class KeycloakController extends Controller
{
    public const ID_TOKEN_SESSION_KEY = 'keycloak_id_token';

    public const CLAIMS_SESSION_KEY = 'keycloak_claims';

    public function __construct(protected KeycloakLoginService $loginService) {}

    public function redirect(): SymfonyRedirect
    {
        abort_unless(self::enabled(), 404);

        return $this->provider()->enablePKCE()->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        abort_unless(self::enabled(), 404);

        if ($request->filled('error')) {
            return $this->failed(__('ui.keycloak_login_failed'));
        }

        $provider = $this->provider()->enablePKCE();

        try {
            $keycloakUser = $provider->user();
        } catch (Throwable $exception) {
            Log::warning('Keycloak girişi tamamlanamadı.', ['error' => $exception::class]);

            return $this->failed(__('ui.keycloak_login_failed'));
        }

        $result = $this->loginService->login($keycloakUser);

        if (! $result['success']) {
            return $this->failed($result['message']);
        }

        Auth::login($result['user']);
        $request->session()->regenerate();
        $request->session()->put(self::ID_TOKEN_SESSION_KEY, $provider->idToken());

        // Only the decoded contents: the access token itself never leaves
        // this request.
        $request->session()->put(self::CLAIMS_SESSION_KEY, [
            'id_token' => self::jwtClaims($provider->idToken()),
            'access_token' => self::jwtClaims($keycloakUser->token ?? null),
            'userinfo' => $keycloakUser->getRaw(),
        ]);

        return redirect()->intended(route('filament.dashboard.pages.dashboard'));
    }

    /**
     * Temporary page for GYS: what Keycloak tells us about the signed-in
     * super admin. On only while KEYCLOAK_SHOW_CLAIMS is set.
     */
    public function claims(Request $request): View
    {
        abort_unless(self::enabled() && config('services.keycloak.show_claims'), 404);
        abort_unless($request->user()?->hasRole('super_admin'), 403);

        return view('auth.keycloak-claims', [
            'claims' => $request->session()->get(self::CLAIMS_SESSION_KEY),
            'idToken' => $request->session()->get(self::ID_TOKEN_SESSION_KEY),
        ]);
    }

    /**
     * The payload of a JWT, without checking the signature: the token came
     * straight from Keycloak's token endpoint over TLS and is only shown.
     *
     * @return array<string, mixed>
     */
    public static function jwtClaims(?string $jwt): array
    {
        $parts = explode('.', (string) $jwt);

        if (count($parts) !== 3) {
            return [];
        }

        $payload = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);

        return is_array($payload) ? $payload : [];
    }

    public static function enabled(): bool
    {
        return (bool) config('services.keycloak.enabled');
    }

    /**
     * Keycloak's sign-out address that comes back to our login page, or null
     * when the user did not come through Keycloak.
     */
    public static function logoutUrl(?string $idToken): ?string
    {
        if (! self::enabled() || blank($idToken)) {
            return null;
        }

        return Socialite::driver('keycloak')->getLogoutUrl(route('login'), config('services.keycloak.client_id'), $idToken);
    }

    protected function provider(): KeycloakProvider
    {
        return Socialite::driver('keycloak');
    }

    protected function failed(string $message): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['username' => $message]);
    }
}
