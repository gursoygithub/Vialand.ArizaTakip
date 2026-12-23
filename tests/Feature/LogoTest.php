<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The logo comes from the site itself: it must not vanish when a file
 * storage is moved or closed.
 */
class LogoTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_login_page_shows_the_sites_own_logo(): void
    {
        $this->assertSame('/img/gursoygrup-logo-wide.png', config('app.logo_url'));
        $this->assertFileExists(public_path('img/gursoygrup-logo-wide.png'));
        $this->get(route('login'))->assertOk()->assertSee('src="/img/gursoygrup-logo-wide.png"', false)->assertDontSee('cloudspark');
    }

    public function test_the_systems_own_mark_is_on_every_screen_and_notice(): void
    {
        foreach (['img/talep-mark.svg', 'img/talep-mark-192.png', 'favicon.ico'] as $file) {
            $this->assertGreaterThan(100, filesize(public_path($file)), $file);
        }

        $this->get(route('login'))->assertSee('src="/img/talep-mark.svg"', false)->assertSee('rel="icon"', false);
        $this->get('/firebase-messaging-sw.js')->assertOk()->assertSee('/img/talep-mark-192.png', false);
    }
}
