<?php

namespace App\Support;

use Illuminate\Support\Arr;
use SocialiteProviders\Keycloak\Provider;

/**
 * The Keycloak provider, exposing the ID token of the login: Keycloak's
 * logout needs it (id_token_hint) to end the Keycloak session too.
 */
class KeycloakProvider extends Provider
{
    public function idToken(): ?string
    {
        return Arr::get($this->credentialsResponseBody ?? [], 'id_token');
    }
}
