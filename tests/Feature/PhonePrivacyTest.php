<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\UserStatusEnum;
use App\Filament\Resources\EmployeeResource\Pages\ViewEmployee;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Models\Employee;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Phone numbers: only with "Telefon numarasını görme", masked until asked
 * for, and never in the page source before that.
 */
class PhonePrivacyTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '5309998877';

    private const MASK = '••• ••• •• ••';

    private Employee $employee;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->account();
        $this->employee = Employee::factory()->create(['phone' => self::PHONE, 'status' => ActiveStatusEnum::ACTIVE]);
        $this->person = $this->account(['phone' => self::PHONE]);
    }

    private function account(array $attributes = []): User
    {
        $user = User::factory()->create(['status' => UserStatusEnum::ACTIVE] + $attributes);
        $user->forceFill(['username' => 'u'.$user->id])->save();

        return $user;
    }

    private function viewer(string ...$extra): User
    {
        $rights = ['view_any_employee', 'view_employee', 'view_all_employees', 'view_any_user', 'view_user', 'update_user', 'view_all_users', ...$extra];

        foreach ($rights as $right) {
            Permission::findOrCreate($right, 'web');
        }

        $viewer = $this->account();
        $viewer->givePermissionTo($rights);
        $this->actingAs($viewer);

        return $viewer;
    }

    public function test_without_the_right_no_page_carries_the_number(): void
    {
        $this->viewer();

        foreach (["/employees/{$this->employee->id}", '/users', "/users/{$this->person->id}", "/users/{$this->person->id}/edit"] as $url) {
            $this->get($url)->assertOk()->assertDontSee(self::PHONE)->assertDontSee(self::MASK);
        }

        Livewire::test(ViewEmployee::class, ['record' => $this->employee->id])->call('togglePhone', $this->employee->id)->assertForbidden();
        Livewire::test(ViewUser::class, ['record' => $this->person->id])->call('togglePhone', $this->person->id)->assertForbidden();
        Livewire::test(ListUsers::class)->assertTableColumnHidden('phone')
            ->searchTable(self::PHONE)->assertCanNotSeeTableRecords([$this->person]);
    }

    public function test_a_supervisor_does_not_see_it_without_the_right(): void
    {
        $supervisor = $this->account();
        $record = Employee::factory()->create(['email' => $supervisor->email, 'status' => ActiveStatusEnum::ACTIVE]);
        Team::factory()->create(['supervisor_employee_id' => $record->id])->members()->attach($this->employee->id);

        $this->actingAs($supervisor)->get("/employees/{$this->employee->id}")->assertOk()
            ->assertDontSee(self::PHONE)->assertDontSee(self::MASK);
    }

    public function test_with_the_right_it_is_masked_until_shown_and_can_be_hidden_again(): void
    {
        $this->viewer('view_phone');

        foreach (["/employees/{$this->employee->id}", "/users/{$this->person->id}"] as $url) {
            $this->get($url)->assertOk()->assertSee(self::MASK)->assertDontSee(self::PHONE);
        }
        $this->get('/users')->assertDontSee(self::PHONE);
        $this->get("/users/{$this->person->id}/edit")->assertOk()->assertDontSee(self::PHONE);

        Livewire::test(ViewEmployee::class, ['record' => $this->employee->id])
            ->callInfolistAction('phone', 'toggle_phone')->assertSee(self::PHONE)
            ->callInfolistAction('phone', 'toggle_phone')->assertDontSee(self::PHONE)->assertSee(self::MASK);

        Livewire::test(ViewUser::class, ['record' => $this->person->id])
            ->call('togglePhone', $this->person->id)->assertSee(self::PHONE)
            ->call('togglePhone', $this->person->id)->assertDontSee(self::PHONE);

        $other = $this->account(['phone' => '5301112233']);
        Livewire::test(ListUsers::class)
            ->call('$set', 'toggledTableColumns.phone', true)->assertSee(self::MASK)->assertDontSee(self::PHONE)
            ->call('togglePhone', $this->person->id)->assertSee(self::PHONE)->assertDontSee($other->phone)
            ->searchTable('5301112233')->assertCanSeeTableRecords([$other])->assertCanNotSeeTableRecords([$this->person]);
    }

    public function test_saving_a_user_keeps_the_number(): void
    {
        $this->viewer('user.role.assign');
        $this->person->assignRole('default');

        Livewire::test(EditUser::class, ['record' => $this->person->id])->call('save')->assertHasNoFormErrors();
        $this->assertSame(self::PHONE, $this->person->fresh()->phone);
    }

    public function test_a_person_without_a_number_shows_a_dash(): void
    {
        $this->viewer('view_phone');
        $this->employee->forceFill(['phone' => null])->save();

        $this->get("/employees/{$this->employee->id}")->assertOk()->assertDontSee(self::MASK);
    }
}
