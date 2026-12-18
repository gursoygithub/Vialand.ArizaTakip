<?php

namespace Tests\Feature;

use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Exceptions\TicketWorkflowException;
use App\Filament\Resources\HoldReasonResource\Pages\ManageHoldReasons;
use App\Filament\Resources\TeamTicketResource\Pages\ViewTeamTicket;
use App\Http\Controllers\Api\V1\LookupController;
use App\Models\Employee;
use App\Models\HoldReason;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketHold;
use App\Models\User;
use App\Services\FcmService;
use App\Services\TicketCommentService;
use App\Services\TicketWorkflowService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Hold reasons managed on the panel (Talep Ayarları › Bekleme Nedenleri):
 * codes stay fixed, reasons are switched off rather than deleted, the
 * system reason cannot be switched off, and "waits for the requester"
 * drives the requester's notice and the resume on their answer.
 */
class HoldReasonsTest extends TestCase
{
    use RefreshDatabase;

    private TicketWorkflowService $workflow;

    private User $requester;

    private User $tech;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00:00'));
        Notification::fake();
        $this->seed(PermissionSeeder::class);
        $this->mock(FcmService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('sendToUser', 'sendToUsers')->andReturnNull();
        });

        $this->requester = $this->person();
        $supervisor = Employee::factory()->create();
        $this->tech = $this->person();
        $this->team = Team::factory()->create(['supervisor_employee_id' => $supervisor->id]);
        $this->team->members()->attach($this->tech->employee->id);
        $this->workflow = app(TicketWorkflowService::class);
    }

    private function person(): User
    {
        $email = fake()->unique()->safeEmail();
        Employee::factory()->create(['email' => $email]);

        $user = User::factory()->create(['email' => $email, 'username' => 'u'.fake()->unique()->numerify('#######')]);
        $user->givePermissionTo(['view_any_team::ticket', 'view_team::ticket', 'create_team::ticket']);

        return $user;
    }

    private function started(): Ticket
    {
        $this->actingAs($this->requester);
        $ticket = $this->workflow->open($this->requester, $this->team, TaskPriorityEnum::High, 'Klima su akıtıyor, bakılması lazım.');
        $supervisor = User::factory()->create(['email' => $this->team->supervisor->email, 'username' => 'amir'.$this->team->id]);

        return $this->workflow->startWork($this->workflow->assign($ticket, $this->tech->employee, $supervisor), $this->tech);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['username' => 'yonetici']);
        $admin->givePermissionTo(collect(['view_any_hold::reason', 'create_hold::reason', 'update_hold::reason'])
            ->map(fn (string $name) => Permission::findOrCreate($name, 'web')));

        return $admin;
    }

    public function test_the_four_reasons_are_there_from_the_start(): void
    {
        $this->assertSame(
            ['awaiting_requester', 'awaiting_parts', 'awaiting_vendor', 'awaiting_approval'],
            HoldReason::query()->ordered()->pluck('code')->all(),
        );
        $this->assertTrue(HoldReason::query()->where('code', 'awaiting_requester')->value('is_system'));
    }

    public function test_a_new_reason_gets_a_fixed_code_and_can_be_used(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(ManageHoldReasons::class)
            ->callAction('create', ['name' => 'Müşteri randevusu bekleniyor', 'note_hint' => 'Randevu tarihini yazın.'])
            ->assertHasNoActionErrors();

        $reason = HoldReason::query()->where('name', 'Müşteri randevusu bekleniyor')->sole();
        $this->assertSame('musteri_randevusu_beklen', $reason->code);

        $reason->update(['name' => 'Randevu bekleniyor', 'code' => 'baska']);
        $this->assertSame('musteri_randevusu_beklen', $reason->fresh()->code);

        $ticket = $this->workflow->hold($this->started(), $this->tech, $reason->code, '19.12 saat 14:00');
        $this->assertSame($reason->code, $ticket->hold_reason);
        $this->assertSame('Randevu bekleniyor', $ticket->holdReason->name);
    }

    public function test_a_switched_off_reason_cannot_be_picked_but_past_holds_keep_their_name(): void
    {
        $ticket = $this->workflow->hold($this->started(), $this->tech, 'awaiting_vendor', 'Servis firması');
        $this->workflow->resume($ticket, $this->tech);

        HoldReason::query()->where('code', 'awaiting_vendor')->update(['is_active' => false]);

        $this->assertSame('Dış firma bekleniyor', TicketHold::query()->sole()->reasonLabel());

        $this->expectException(TicketWorkflowException::class);
        $this->workflow->hold($ticket->fresh(), $this->tech, 'awaiting_vendor', 'Servis firması');
    }

    public function test_the_system_reason_stays_on_and_keeps_waiting_for_the_requester(): void
    {
        $system = HoldReason::query()->where('code', 'awaiting_requester')->sole();

        $system->update(['name' => 'Sizden bilgi bekliyoruz', 'is_active' => false, 'waits_for_requester' => false]);

        $system->refresh();
        $this->assertSame('Sizden bilgi bekliyoruz', $system->name);
        $this->assertTrue($system->is_active);
        $this->assertTrue($system->waits_for_requester);
    }

    public function test_reasons_are_never_deleted(): void
    {
        $this->assertFalse($this->admin()->can('delete', HoldReason::query()->first()));
    }

    public function test_a_reason_that_waits_for_the_requester_resumes_on_their_answer(): void
    {
        $reason = HoldReason::create(['name' => 'Fotoğraf bekleniyor', 'waits_for_requester' => true]);
        $ticket = $this->workflow->hold($this->started(), $this->tech, $reason, 'Arızanın fotoğrafını ekler misiniz?');

        // A plain note is not the answer: the request keeps waiting.
        app(TicketCommentService::class)->addComment($ticket, $this->requester, 'Teşekkürler, bakıyorum.');
        $this->assertSame(TaskStatusEnum::ON_HOLD, $ticket->fresh()->status);

        // "Cevap Ver": the answer goes under the question and the request goes on.
        $question = $ticket->fresh()->currentHoldEntry();
        $answer = app(TicketCommentService::class)->addComment($ticket->fresh(), $this->requester, 'Fotoğraf ekte.', $question->id);

        $this->assertSame(TaskStatusEnum::IN_PROGRESS, $ticket->fresh()->status);
        $this->assertSame($question->id, $answer->parent_id);
    }

    public function test_the_hold_form_offers_active_reasons_with_their_hint(): void
    {
        HoldReason::query()->where('code', 'awaiting_vendor')->update(['is_active' => false]);
        $ticket = $this->started();
        $this->actingAs($this->tech);

        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->mountAction('hold')
            ->assertSee('Parça / tedarik bekleniyor')
            ->assertDontSee('Dış firma bekleniyor')
            ->setActionData(['reason' => 'awaiting_approval'])
            ->assertSee('Kimin onayının beklendiğini yazın.');
    }

    public function test_the_app_gets_the_active_reasons_and_their_codes(): void
    {
        $reasons = app(LookupController::class)
            ->index(request())->getData(true)['data']['hold_reasons'];

        $this->assertSame('awaiting_requester', $reasons[0]['value']);
        $this->assertSame('Onay bekleniyor', $reasons[3]['label']);
        $this->assertSame('Kimin onayının beklendiğini yazın.', $reasons[3]['note_hint']);
    }

    public function test_whoever_manages_ticket_types_gets_the_screen_once(): void
    {
        $typeAdmin = Role::findOrCreate('Tanım Yöneticisi', 'web');
        $typeAdmin->givePermissionTo(Permission::findOrCreate('update_ticket::type', 'web'));
        $other = Role::findOrCreate('Ekip Amiri', 'web');

        (require database_path('migrations/2026_12_17_030000_grant_hold_reasons_to_ticket_type_managers.php'))->up();

        $this->assertTrue($typeAdmin->fresh()->hasPermissionTo('view_any_hold::reason'));
        $this->assertTrue($typeAdmin->fresh()->hasPermissionTo('update_hold::reason'));
        $this->assertFalse($other->fresh()->hasPermissionTo('view_any_hold::reason'));
    }
}
