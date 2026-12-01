<?php

namespace Tests\Feature;

use App\Enums\UserStatusEnum;
use App\Http\Controllers\KeycloakController;
use App\Models\Employee;
use App\Models\User;
use App\Services\KeycloakLoginService;
use App\Support\KeycloakProvider;
use Database\Seeders\PermissionSeeder;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/**
 * Keycloak SSO (Adım 1): who gets in, which account they land on, and that
 * logout also signs them out of Keycloak.
 */
class KeycloakLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);

        config([
            'services.keycloak.enabled' => true,
            'services.keycloak.base_url' => 'https://auth.example.com',
            'services.keycloak.realms' => 'GYS',
            'services.keycloak.client_id' => 'ticket-web',
            'services.keycloak.client_secret' => 'secret',
            'services.keycloak.redirect' => 'https://ticket.example.com/auth/callback',
        ]);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function keycloakUser(array $claims = []): SocialiteUser
    {
        $claims = array_merge([
            'sub' => 'a1b2c3d4-0000-0000-0000-000000000001',
            'preferred_username' => 'ali.veli',
            'email' => 'ali.veli@example.com',
            'name' => 'Ali Veli',
            'given_name' => 'Ali',
            'family_name' => 'Veli',
        ], $claims);

        return (new SocialiteUser)->setRaw($claims)->map([
            'id' => $claims['sub'],
            'nickname' => $claims['preferred_username'],
            'name' => $claims['name'],
            'email' => $claims['email'],
        ]);
    }

    private function fakeCallback(SocialiteUser $user, ?string $idToken = 'id-token-1'): void
    {
        $provider = Mockery::mock(KeycloakProvider::class);
        $provider->shouldReceive('enablePKCE')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($user);
        $provider->shouldReceive('idToken')->andReturn($idToken);

        Socialite::shouldReceive('driver')->with('keycloak')->andReturn($provider);
    }

    public function test_switched_off_keycloak_routes_are_not_found_and_no_button_shows(): void
    {
        config(['services.keycloak.enabled' => false]);

        $this->get(route('login.keycloak'))->assertNotFound();
        $this->get(route('login.keycloak.callback'))->assertNotFound();
        $this->get(route('login'))->assertOk()->assertDontSee(__('ui.keycloak_login_button'));
    }

    public function test_login_page_offers_keycloak_and_redirect_uses_pkce(): void
    {
        $this->get(route('login'))->assertOk()->assertSee(__('ui.keycloak_login_button'));

        $location = $this->get(route('login.keycloak'))->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://auth.example.com/realms/GYS/protocol/openid-connect/auth?', $location);
        $this->assertStringContainsString('client_id=ticket-web', $location);
        $this->assertStringContainsString('code_challenge_method=S256', $location);
        $this->assertStringContainsString('scope=openid', $location);
    }

    public function test_existing_ldap_account_is_found_by_username_and_keeps_its_roles(): void
    {
        $user = User::factory()->create(['username' => 'Ali.Veli', 'email' => 'eski@example.com', 'status' => UserStatusEnum::ACTIVE]);
        $user->assignRole('super_admin');
        $this->fakeCallback($this->keycloakUser());

        $this->get(route('login.keycloak.callback', ['code' => 'x', 'state' => 'y']))
            ->assertRedirect(route('filament.dashboard.pages.dashboard'))
            ->assertSessionHas(KeycloakController::ID_TOKEN_SESSION_KEY, 'id-token-1');

        $this->assertAuthenticatedAs($user);
        $user->refresh();
        $this->assertSame('a1b2c3d4-0000-0000-0000-000000000001', $user->keycloak_sub);
        $this->assertSame('ali.veli@example.com', $user->email);
        $this->assertTrue($user->hasRole('super_admin'));
        $this->assertSame(1, User::query()->count());
    }

    public function test_later_logins_find_the_account_by_sub_even_after_a_rename(): void
    {
        $user = User::factory()->create(['username' => 'ali.veli', 'status' => UserStatusEnum::ACTIVE]);
        $user->keycloak_sub = 'a1b2c3d4-0000-0000-0000-000000000001';
        $user->save();
        $this->fakeCallback($this->keycloakUser(['preferred_username' => 'ali.veli2', 'email' => 'yeni@example.com']));

        $this->get(route('login.keycloak.callback', ['code' => 'x']))->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $this->assertSame('ali.veli', $user->fresh()->username, 'username stays as it was');
    }

    public function test_unknown_person_gets_a_new_account_linked_to_hr_by_email(): void
    {
        $employee = Employee::factory()->create(['email' => 'ali.veli@example.com']);
        $this->fakeCallback($this->keycloakUser(['preferred_username' => 'GURSOY\\Ali.Veli']));

        $this->get(route('login.keycloak.callback', ['code' => 'x']))->assertRedirect();

        $user = User::query()->where('keycloak_sub', 'a1b2c3d4-0000-0000-0000-000000000001')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('ali.veli', $user->username);
        $this->assertSame('Ali Veli', $user->name);
        $this->assertSame($employee->employee_id, $user->employee_id);
        $this->assertTrue($user->hasRole('default'));
    }

    public function test_account_bound_to_another_keycloak_id_is_refused(): void
    {
        $user = User::factory()->create(['username' => 'ali.veli', 'status' => UserStatusEnum::ACTIVE]);
        $user->keycloak_sub = 'baska-kimlik';
        $user->save();
        $this->fakeCallback($this->keycloakUser());

        $this->get(route('login.keycloak.callback', ['code' => 'x']))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['username' => __('ui.keycloak_account_conflict')]);

        $this->assertGuest();
    }

    public function test_inactive_account_is_refused(): void
    {
        User::factory()->create(['username' => 'ali.veli', 'status' => UserStatusEnum::INACTIVE]);
        $this->fakeCallback($this->keycloakUser());

        $this->get(route('login.keycloak.callback', ['code' => 'x']))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['username' => __('ui.access_denied')]);

        $this->assertGuest();
    }

    public function test_keycloak_error_or_failed_exchange_goes_back_to_login(): void
    {
        $this->get(route('login.keycloak.callback', ['error' => 'access_denied']))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['username' => __('ui.keycloak_login_failed')]);

        $provider = Mockery::mock(KeycloakProvider::class);
        $provider->shouldReceive('enablePKCE')->andReturnSelf();
        $provider->shouldReceive('user')->andThrow(new InvalidStateException);
        Socialite::shouldReceive('driver')->with('keycloak')->andReturn($provider);

        $this->get(route('login.keycloak.callback', ['code' => 'x', 'state' => 'sahte']))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['username' => __('ui.keycloak_login_failed')]);

        $this->assertGuest();
    }

    public function test_new_account_without_an_email_is_refused(): void
    {
        $this->fakeCallback($this->keycloakUser(['email' => null]));

        $this->get(route('login.keycloak.callback', ['code' => 'x']))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['username' => __('ui.keycloak_login_failed')]);

        $this->assertGuest();
        $this->assertSame(0, User::query()->count());
    }

    public function test_email_of_another_account_is_not_taken_over(): void
    {
        User::factory()->create(['username' => 'baskasi', 'email' => 'ali.veli@example.com']);
        $user = User::factory()->create(['username' => 'ali.veli', 'email' => 'eski@example.com', 'status' => UserStatusEnum::ACTIVE]);
        $this->fakeCallback($this->keycloakUser());

        $this->get(route('login.keycloak.callback', ['code' => 'x']))->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $this->assertSame('eski@example.com', $user->fresh()->email);
    }

    public function test_real_provider_keeps_the_id_token_for_logout(): void
    {
        $user = User::factory()->create(['username' => 'ali.veli', 'status' => UserStatusEnum::ACTIVE]);
        $http = new MockHandler([
            new Response(200, [], json_encode(['access_token' => 'at', 'id_token' => 'gercek-id-token', 'expires_in' => 300])),
            new Response(200, [], json_encode(['sub' => 'a1b2', 'preferred_username' => 'ali.veli', 'email' => 'ali.veli@example.com', 'name' => 'Ali Veli'])),
        ]);
        config(['services.keycloak.guzzle' => ['handler' => HandlerStack::create($http)]]);

        $this->withSession(['state' => 'durum', 'code_verifier' => 'dogrulayici'])
            ->get(route('login.keycloak.callback', ['code' => 'kod', 'state' => 'durum']))
            ->assertRedirect(route('filament.dashboard.pages.dashboard'))
            ->assertSessionHas(KeycloakController::ID_TOKEN_SESSION_KEY, 'gercek-id-token');

        $this->assertAuthenticatedAs($user);
    }

    private static function jwt(array $claims): string
    {
        $part = fn (array $data): string => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');

        return $part(['alg' => 'RS256']).'.'.$part($claims).'.imza';
    }

    public function test_login_keeps_the_decoded_claims_but_not_the_access_token(): void
    {
        User::factory()->create(['username' => 'ali.veli', 'status' => UserStatusEnum::ACTIVE]);
        $accessToken = self::jwt(['sub' => 'a1b2', 'realm_access' => ['roles' => ['ticket']]]);
        $http = new MockHandler([
            new Response(200, [], json_encode(['access_token' => $accessToken, 'id_token' => self::jwt(['sub' => 'a1b2', 'preferred_username' => 'ali.veli']), 'expires_in' => 300])),
            new Response(200, [], json_encode(['sub' => 'a1b2', 'preferred_username' => 'ali.veli', 'email' => 'ali.veli@example.com', 'name' => 'Ali Veli'])),
        ]);
        config(['services.keycloak.guzzle' => ['handler' => HandlerStack::create($http)]]);

        $this->withSession(['state' => 'durum', 'code_verifier' => 'dogrulayici'])
            ->get(route('login.keycloak.callback', ['code' => 'kod', 'state' => 'durum']))
            ->assertRedirect();

        $claims = session(KeycloakController::CLAIMS_SESSION_KEY);
        $this->assertSame('ali.veli', $claims['id_token']['preferred_username']);
        $this->assertSame(['ticket'], $claims['access_token']['realm_access']['roles']);
        $this->assertSame('ali.veli@example.com', $claims['userinfo']['email']);
        $this->assertStringNotContainsString($accessToken, json_encode(session()->all()) ?: '', 'the access token itself is never kept');
    }

    public function test_claims_page_is_off_by_default_and_only_for_super_admin(): void
    {
        $user = User::factory()->create(['username' => 'ali.veli', 'status' => UserStatusEnum::ACTIVE]);
        $claims = ['id_token' => ['sub' => 'a1b2', 'preferred_username' => 'ali.veli'], 'access_token' => [], 'userinfo' => ['email' => 'ali.veli@example.com']];

        $this->actingAs($user)->get(route('keycloak.claims'))->assertNotFound();

        config(['services.keycloak.show_claims' => true]);
        $this->actingAs($user)->get(route('keycloak.claims'))->assertForbidden();

        $user->assignRole('super_admin');
        $this->actingAs($user)
            ->withSession([KeycloakController::CLAIMS_SESSION_KEY => $claims, KeycloakController::ID_TOKEN_SESSION_KEY => 'ham-id-token'])
            ->get(route('keycloak.claims'))
            ->assertOk()
            ->assertSee('preferred_username')
            ->assertSee('ali.veli@example.com')
            ->assertSee('ham-id-token')
            ->assertSee(__('ui.keycloak_claims_section_empty'));

        $this->actingAs($user)->withSession([KeycloakController::CLAIMS_SESSION_KEY => null])
            ->get(route('keycloak.claims'))->assertOk()->assertSee(__('ui.keycloak_claims_none'));
    }

    public function test_username_is_normalised(): void
    {
        $this->assertSame('ali.veli', KeycloakLoginService::usernameFrom('ALI.VELI@gursoy.local'));
        $this->assertSame('ali.veli', KeycloakLoginService::usernameFrom('GURSOY\\ali.veli'));
        $this->assertNull(KeycloakLoginService::usernameFrom('  '));
    }

    public function test_logout_signs_out_of_keycloak_when_logged_in_through_it(): void
    {
        $user = User::factory()->create(['username' => 'ali.veli', 'status' => UserStatusEnum::ACTIVE]);

        $location = $this->actingAs($user)
            ->withSession([KeycloakController::ID_TOKEN_SESSION_KEY => 'id-token-1'])
            ->post(route('filament.dashboard.auth.logout'))
            ->assertRedirect()
            ->headers->get('Location');

        $this->assertStringStartsWith('https://auth.example.com/realms/GYS/protocol/openid-connect/logout?', $location);
        $this->assertStringContainsString('id_token_hint=id-token-1', $location);
        $this->assertStringContainsString('post_logout_redirect_uri='.urlencode(route('login')), $location);
        $this->assertGuest();
    }

    public function test_logout_without_keycloak_stays_local(): void
    {
        $user = User::factory()->create(['username' => 'sa', 'status' => UserStatusEnum::ACTIVE]);

        $location = $this->actingAs($user)
            ->post(route('filament.dashboard.auth.logout'))
            ->assertRedirect()
            ->headers->get('Location');

        $this->assertStringNotContainsString('auth.example.com', $location);
        $this->assertGuest();
    }
}
