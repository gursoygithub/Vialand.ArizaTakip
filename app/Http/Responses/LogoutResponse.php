<?php

namespace App\Http\Responses;

use App\Http\Controllers\KeycloakController;
use Filament\Http\Responses\Auth\Contracts\LogoutResponse as Responsable;
use Filament\Http\Responses\Auth\LogoutResponse as FilamentLogoutResponse;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * After the panel logout, somebody who came through Keycloak is signed out
 * there too; otherwise the login button would let them straight back in.
 */
class LogoutResponse implements Responsable
{
    public const ID_TOKEN_ATTRIBUTE = 'keycloak_id_token';

    public function toResponse($request): RedirectResponse|Redirector
    {
        $keycloakLogoutUrl = KeycloakController::logoutUrl($request->attributes->get(self::ID_TOKEN_ATTRIBUTE));

        return $keycloakLogoutUrl
            ? redirect()->away($keycloakLogoutUrl)
            : (new FilamentLogoutResponse)->toResponse($request);
    }
}
