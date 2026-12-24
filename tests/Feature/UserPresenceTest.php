<?php

namespace Tests\Feature;

use App\Enums\UserStatusEnum;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Filament\Resources\UserResource\Widgets\WhoIsHere;
use App\Models\User;
use App\Services\UserPresence;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Kullanıcılar: who is here now, who was here last and when.
 */
class UserPresenceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        Role::findOrCreate('super_admin', 'web');
        // Ids up to 1 belong to the system account and never show.
        $this->person('Sistem Hesabı');
        $this->admin = $this->person('Yönetici Kişi');
        $this->admin->assignRole('super_admin');
    }

    private function person(string $name, array $attributes = []): User
    {
        $user = User::factory()->create(['name' => $name, 'status' => UserStatusEnum::ACTIVE]);
        $user->forceFill(['username' => 'u'.$user->id] + $attributes)->save();

        return $user;
    }

    public function test_a_panel_page_marks_the_person_as_here_without_touching_the_history(): void
    {
        $this->travelTo('2026-12-24 10:00:00');
        $changedAt = $this->admin->fresh()->updated_at;
        $logged = Activity::query()->count();

        $this->travelTo('2026-12-24 10:05:00');
        $this->actingAs($this->admin)->get('/')->assertOk();

        $user = $this->admin->fresh();
        $this->assertTrue($user->isOnline());
        $this->assertSame(UserPresence::PANEL, $user->last_seen_via);
        $this->assertSame('2026-12-24 10:05:00', $user->last_seen_at->toDateTimeString());
        $this->assertNull($user->last_login_at);
        $this->assertEquals($changedAt, $user->updated_at);
        $this->assertSame($logged, Activity::query()->count());
    }

    public function test_writes_at_most_once_a_minute_and_goes_offline_when_quiet(): void
    {
        $presence = app(UserPresence::class);

        $this->travelTo('2026-12-24 10:00:00');
        $presence->seen($this->admin->fresh(), UserPresence::PANEL);
        $this->travelTo('2026-12-24 10:00:40');
        $presence->seen($this->admin->fresh(), UserPresence::PANEL);
        $this->assertSame('10:00:00', $this->admin->fresh()->last_seen_at->format('H:i:s'));

        // Moving to the phone shows at once.
        $presence->seen($this->admin->fresh(), UserPresence::MOBILE);
        $this->assertSame(UserPresence::MOBILE, $this->admin->fresh()->last_seen_via);

        $this->travelTo('2026-12-24 10:05:00');
        $this->assertFalse($this->admin->fresh()->isOnline());
        $this->assertSame(0, User::query()->online()->count());
    }

    public function test_sign_in_and_sign_out(): void
    {
        $this->travelTo('2026-12-24 10:00:00');
        Auth::login($this->admin);
        $this->assertSame('10:00:00', $this->admin->fresh()->last_login_at->format('H:i:s'));
        $this->assertTrue($this->admin->fresh()->isOnline());

        $this->travelTo('2026-12-24 10:00:20');
        Auth::logout();
        $user = $this->admin->fresh();
        $this->assertFalse($user->isOnline());
        $this->assertNotNull($user->last_seen_at);

        // Back within the same minute: online again.
        $this->travelTo('2026-12-24 10:00:30');
        Auth::login($user);
        $this->assertTrue($user->fresh()->isOnline());
    }

    public function test_list_tabs_and_figures_agree(): void
    {
        $here = $this->person('Elif Şahin', ['last_seen_at' => now(), 'last_seen_via' => 'mobile', 'online_until' => now()->addMinutes(2)]);
        $away = $this->person('Ali Yılmaz', ['last_seen_at' => now()->subDays(3), 'last_seen_via' => 'panel', 'online_until' => now()->subDays(3)]);
        $never = $this->person('Zeynep Demir');
        $closed = $this->person('Mehmet Öztürk', ['status' => UserStatusEnum::INACTIVE]);

        $this->actingAs($this->admin);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$here, $away, $never, $closed], inOrder: false)
            ->assertSee('Şu an çevrimiçi')
            ->set('activeTab', 'online')->assertCanSeeTableRecords([$here])->assertCanNotSeeTableRecords([$away, $never])
            ->set('activeTab', 'never')->assertCanSeeTableRecords([$never])->assertCanNotSeeTableRecords([$here, $away])
            ->set('activeTab', 'inactive')->assertCanSeeTableRecords([$closed])->assertCanNotSeeTableRecords([$here])
            ->set('activeTab', 'all')->searchTable('Elif')->assertCanSeeTableRecords([$here])->assertCanNotSeeTableRecords([$away]);

        Livewire::test(WhoIsHere::class)
            ->assertViewHas('onlineCount', 1)
            ->assertViewHas('week', 2)
            ->assertViewHas('total', 4);
    }

    public function test_figures_cover_only_the_accounts_the_viewer_sees(): void
    {
        $this->person('Elif Şahin', ['last_seen_at' => now(), 'online_until' => now()->addMinutes(2)]);

        $limited = $this->person('Sınırlı Kişi');
        Permission::findOrCreate('view_any_user', 'web');
        Permission::findOrCreate('view_user', 'web');
        $limited->givePermissionTo('view_any_user', 'view_user');
        $this->actingAs($limited);

        Livewire::test(WhoIsHere::class)->assertViewHas('onlineCount', 0)->assertViewHas('total', 0);

        $this->actingAs($this->person('Yetkisiz Kişi'));
        $this->assertFalse(WhoIsHere::canView());
        $this->get('/users')->assertForbidden();
    }

    public function test_detail_page(): void
    {
        $user = $this->person('Elif Şahin', ['title' => 'Uzman', 'last_login_at' => now()->subHours(2), 'last_seen_at' => now(), 'last_seen_via' => 'mobile', 'online_until' => now()->addMinutes(2), 'email' => 'mobil-5@mobil.invalid']);

        $this->actingAs($this->admin)->get("/users/{$user->id}")->assertOk()
            ->assertSee('Elif Şahin')->assertSee('Şu an çevrimiçi')->assertSee('Mobil uygulama')->assertSee('EŞ')
            ->assertDontSee('mobil.invalid');

        Livewire::test(ViewUser::class, ['record' => $user->id])->assertSuccessful();
        $this->get('/users/create')->assertNotFound();
    }
}
