<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\UserStatusEnum;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketAssignment;
use App\Models\TicketType;
use App\Models\User;
use App\Services\FcmService;
use Database\Seeders\DemoRequestModelSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * The demo seeder builds types, teams and requests in every stage with
 * only the named people, refuses to guess anyone, and can run twice.
 */
class DemoRequestModelSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->mock(FcmService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('sendToUser')->andReturnNull();
            $mock->shouldReceive('sendToUsers')->andReturnNull();
        });
        $this->seed(PermissionSeeder::class);
        User::factory()->create(['username' => config('app.admin.username'), 'status' => UserStatusEnum::ACTIVE])->assignRole('super_admin');
    }

    private function namedPeople(): void
    {
        foreach (['KEMAL MURAT DERVENT' => '11111111110', 'YUNUS BEL' => '22222222220', 'MAHAMOUD BRAHIM ADOUM' => '33333333330'] as $name => $tc) {
            Employee::factory()->create(['name' => $name, 'tc_no' => $tc, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.com', 'status' => ActiveStatusEnum::ACTIVE]);
        }
    }

    public function test_seeder_builds_the_demo_with_only_the_named_people_and_can_run_twice(): void
    {
        $this->namedPeople();
        $bystander = Employee::factory()->create(['status' => ActiveStatusEnum::ACTIVE]);

        $this->seed(DemoRequestModelSeeder::class);
        $this->seed(DemoRequestModelSeeder::class);

        $this->assertSame(3, TicketType::count());
        $this->assertSame(3, Team::count());
        $this->assertSame(0, Holiday::count(), 'holidays come from the install, not the demo');
        $this->assertSame(11, Ticket::count(), 'requests are created once');

        foreach (Team::with('slaPolicies', 'supervisor')->get() as $team) {
            $this->assertCount(4, $team->slaPolicies, $team->name);
            $this->assertCount(0, $team->members, $team->name);
        }

        $named = Employee::query()->whereIn('name', ['KEMAL MURAT DERVENT', 'YUNUS BEL', 'MAHAMOUD BRAHIM ADOUM'])->pluck('id')->all();
        $this->assertEmpty(array_diff(TicketAssignment::query()->pluck('employee_id')->unique()->all(), $named), 'nobody else works a request');
        $this->assertFalse(TicketAssignment::query()->where('employee_id', $bystander->id)->exists());

        $statuses = Ticket::query()->pluck('status')->map(fn (TaskStatusEnum $status): int => $status->value)->unique()->sort()->values()->all();
        $this->assertSame([10, 11, 12, 13, 14, 15, 16], $statuses, 'every stage is shown');
    }

    public function test_a_missing_person_stops_the_seeder_instead_of_picking_someone(): void
    {
        Employee::factory()->create(['name' => 'KEMAL MURAT DERVENT', 'status' => ActiveStatusEnum::ACTIVE]);
        Employee::factory()->count(3)->create(['status' => ActiveStatusEnum::ACTIVE]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('YUNUS BEL');

        $this->seed(DemoRequestModelSeeder::class);
    }
}
