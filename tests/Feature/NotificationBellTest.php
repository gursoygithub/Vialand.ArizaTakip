<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Filament\Notifications\Livewire\DatabaseNotifications;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The bell: unread notices stand out and the count is red.
 */
class NotificationBellTest extends TestCase
{
    use RefreshDatabase;

    public function test_unread_notices_are_marked_and_read_ones_step_back(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        Notification::make()->title('Okunmamış')->sendToDatabase($user);
        Notification::make()->title('Okunmuş')->sendToDatabase($user);
        $user->notifications()->where('data->title', 'Okunmuş')->update(['read_at' => now()]);

        $this->actingAs($user);

        Livewire::test(DatabaseNotifications::class)
            ->assertSeeHtml('tps-notification-unread')
            ->assertSeeHtml('tps-notification-read')
            ->assertSeeHtml('fi-color-danger');
    }
}
