<?php

namespace App\Support;

use Illuminate\Support\Arr;
use SocialiteProviders\Keycloak\Provider;

/**
 * The Keycloak provider, keeping the ID token of the login: Keycloak's
 * logout needs it (id_token_hint) to sign the user out without asking.
 */
class KeycloakProvider extends Provider
{
    protected ?string $idToken = null;

    public function idToken(): ?string
    {
        return $this->idToken;
    }

    /**
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $user
     */
    protected function userInstance(array $response, array $user)
    {
        $this->idToken = Arr::get($response, 'id_token');

        return parent::userInstance($response, $user);
    }
}
