<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\FormFieldTypeEnum;
use App\Enums\LocationRequirementEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\UserStatusEnum;
use App\Filament\Resources\TeamTicketResource;
use App\Filament\Resources\TeamTicketResource\Pages\CreateTeamTicket;
use App\Filament\Resources\TeamTicketResource\Pages\ListTeamTickets;
use App\Filament\Resources\TeamTicketResource\Pages\ViewTeamTicket;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use App\Notifications\TicketCommentNotification;
use App\Services\TicketCommentService;
use App\Services\TicketWorkflowService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Filament\Tables\Columns\Column;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;
use App\Models\TicketView;
use App\Notifications\TeamTicketNotification;
use App\Enums\TeamTicketEventEnum;
use App\Services\TicketViews;
use Illuminate\Support\Facades\Notification;

class TeamTicketScreensTest extends TestCase
{
    use RefreshDatabase;

    private TicketType $type;

    private Team $team;

    private User $requester;

    private User $supervisor;

    private User $tech;

    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-16 10:00:00'));
        $this->seed(PermissionSeeder::class);

        $this->requester = $this->person()[1];
        [$supervisorEmployee, $this->supervisor] = $this->person();
        [$techEmployee, $this->tech] = $this->person();
        $this->outsider = $this->person()[1];

        $this->actingAs($this->requester);

        $this->type = TicketType::factory()->create([
            'name' => 'IT Destek',
            'location_requirement' => LocationRequirementEnum::Hidden,
            'form_fields' => [
                ['key' => 'asset_no', 'label' => 'Demirbaş No', 'type' => FormFieldTypeEnum::Text->value, 'required' => true],
                ['key' => 'device', 'label' => 'Cihaz', 'type' => FormFieldTypeEnum::Select->value, 'options' => ['Yazıcı', 'Bilgisayar'], 'required' => false],
            ],
        ]);
        $this->team = Team::factory()->create([
            'ticket_type_id' => $this->type->id,
            'supervisor_employee_id' => $supervisorEmployee->id,
        ]);
        $this->team->members()->attach($techEmployee->id);
    }

    /**
     * Panel user with the ticket permissions a normal role gets.
     *
     * @return array{0: Employee, 1: User}
     */
    private function person(?Company $company = null): array
    {
        $email = fake()->unique()->safeEmail();
        $user = User::factory()->create([
            'email' => $email,
            'username' => 'u'.fake()->unique()->numerify('#######'),
            'status' => UserStatusEnum::ACTIVE,
        ]);
        $user->givePermissionTo(['view_any_team::ticket', 'view_team::ticket', 'create_team::ticket']);
        $employee = Employee::factory()->create([
            'email' => $email,
            'status' => ActiveStatusEnum::ACTIVE,
            'company_id' => $company?->id,
        ]);

        return [$employee, $user];
    }

    private function openTicket(?User $requester = null): Ticket
    {
        return app(TicketWorkflowService::class)->open(
            $requester ?? $this->requester,
            $this->team,
            TaskPriorityEnum::High,
            'Muhasebe yazıcısı çıktı vermiyor.',
            ['asset_no' => 'DMR-1001'],
        );
    }

    // ── Create ──────────────────────────────────────────────────────────

    public function test_requester_opens_a_request_with_type_team_and_custom_fields(): void
    {
        Livewire::test(CreateTeamTicket::class)
            ->fillForm([
                'ticket_type_id' => $this->type->id,
                'team_id' => $this->team->id,
                'priority' => TaskPriorityEnum::Urgent->value,
                'custom_fields' => ['asset_no' => 'DMR-42', 'device' => 'Yazıcı'],
                'title' => 'Test konusu',
                'description' => 'Yazıcı kağıt sıkıştırıyor ve çıktı vermiyor.',
            ])
            ->call('create')
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $ticket = Ticket::whereNotNull('team_id')->sole();
        $this->assertSame($this->team->id, $ticket->team_id);
        $this->assertSame($this->type->id, $ticket->ticket_type_id);
        $this->assertSame(TaskStatusEnum::OPEN, $ticket->status);
        $this->assertSame(['asset_no' => 'DMR-42', 'device' => 'Yazıcı'], $ticket->custom_fields);
        $this->assertSame('Test konusu', $ticket->title);
        $this->assertSame($this->requester->id, $ticket->created_by);
        $this->assertNotNull($ticket->currentCycle);
    }

    public function test_the_subject_is_required_on_the_form(): void
    {
        Livewire::test(CreateTeamTicket::class)
            ->fillForm([
                'ticket_type_id' => $this->type->id,
                'team_id' => $this->team->id,
                'custom_fields' => ['asset_no' => 'DMR-42'],
                'description' => 'Yazıcı kağıt sıkıştırıyor ve çıktı vermiyor.',
            ])
            ->call('create')
            ->assertHasFormErrors(['title' => 'required']);

        $this->assertSame(0, Ticket::whereNotNull('team_id')->count());
    }

    public function test_required_custom_field_is_validated_on_the_form(): void
    {
        Livewire::test(CreateTeamTicket::class)
            ->fillForm([
                'ticket_type_id' => $this->type->id,
                'team_id' => $this->team->id,
                'priority' => TaskPriorityEnum::Low->value,
                'title' => 'Test konusu',
                'description' => 'Açıklama yeterince uzun.',
            ])
            ->call('create')
            ->assertHasFormErrors(['custom_fields.asset_no' => 'required']);
    }

    /**
     * Mirrors the browser: the type is picked first (which resets the custom
     * fields), then the team, then the type's own fields one by one.
     */
    public function test_required_select_custom_field_is_accepted_when_filled_step_by_step(): void
    {
        $this->type->update(['form_fields' => [
            ['key' => 'device_kind', 'label' => 'Konu', 'type' => FormFieldTypeEnum::Select->value, 'options' => ['Bilgisayar', 'Yazıcı'], 'required' => true],
            ['key' => 'asset_no', 'label' => 'Demirbaş No', 'type' => FormFieldTypeEnum::Text->value, 'required' => false],
        ]]);

        Livewire::test(CreateTeamTicket::class)
            ->fillForm(['ticket_type_id' => $this->type->id])
            ->assertSet('data.custom_fields', ['device_kind' => null, 'asset_no' => null])
            ->fillForm(['team_id' => $this->team->id])
            ->set('data.custom_fields.device_kind', 'Bilgisayar')
            ->set('data.custom_fields.asset_no', 'PC01')
            ->set('data.title', 'Bilgisayar açılmıyor')
            ->set('data.description', 'merhaba bu bir testtir.')
            ->call('create')
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $this->assertSame(
            ['device_kind' => 'Bilgisayar', 'asset_no' => 'PC01'],
            Ticket::whereNotNull('team_id')->sole()->custom_fields,
        );
    }

    public function test_team_must_belong_to_the_selected_type(): void
    {
        $otherTeam = Team::factory()->create();

        Livewire::test(CreateTeamTicket::class)
            ->fillForm([
                'ticket_type_id' => $this->type->id,
                'team_id' => $otherTeam->id,
                'priority' => TaskPriorityEnum::Low->value,
                'custom_fields' => ['asset_no' => 'X'],
                'title' => 'Test konusu',
                'description' => 'Açıklama yeterince uzun.',
            ])
            ->call('create')
            ->callMountedAction()
            ->assertHasFormErrors(['team_id']);

        $this->assertSame(0, Ticket::whereNotNull('team_id')->count());
    }

    public function test_location_is_required_when_the_type_asks_for_it(): void
    {
        $this->type->update(['location_requirement' => LocationRequirementEnum::Required, 'form_fields' => []]);

        Livewire::test(CreateTeamTicket::class)
            ->fillForm([
                'ticket_type_id' => $this->type->id,
                'team_id' => $this->team->id,
                'priority' => TaskPriorityEnum::Low->value,
                'title' => 'Test konusu',
                'description' => 'Açıklama yeterince uzun.',
            ])
            ->call('create')
            ->assertHasFormErrors(['area_id' => 'required', 'sub_area_id' => 'required']);
    }

    public function test_type_can_be_preselected_from_the_url(): void
    {
        $this->get(TeamTicketResource::getUrl('create', ['type' => $this->type->id]))->assertOk();

        Livewire::withQueryParams(['type' => $this->type->id])
            ->test(CreateTeamTicket::class)
            ->assertFormSet(['ticket_type_id' => $this->type->id, 'priority' => TaskPriorityEnum::Medium->value]);
    }

    public function test_type_fields_share_the_row_by_how_many_there_are(): void
    {
        $spans = fn (): array => collect(TeamTicketResource::customFieldComponents($this->type->id))
            ->map(fn ($component): mixed => $component->getColumnSpan()['md'] ?? $component->getColumnSpan()['default'])
            ->all();

        // Two short fields: half each.
        $this->assertSame([3, 3], $spans());

        $this->type->update(['form_fields' => [['key' => 'topic', 'label' => 'Konu', 'type' => FormFieldTypeEnum::Text->value]]]);
        $this->assertSame([6], $spans());

        $this->type->update(['form_fields' => collect(range(1, 3))->map(fn (int $no): array => ['key' => 'f'.$no, 'label' => 'Alan '.$no, 'type' => FormFieldTypeEnum::Text->value])
            ->push(['key' => 'notes', 'label' => 'Not', 'type' => FormFieldTypeEnum::Textarea->value])->all()]);
        $this->assertSame([2, 2, 2, 'full'], $spans());
    }

    // ── Visibility ──────────────────────────────────────────────────────

    public function test_each_person_sees_only_what_concerns_them(): void
    {
        $ticket = $this->openTicket();

        foreach ([$this->requester, $this->supervisor, $this->tech] as $user) {
            $this->assertTrue(Ticket::visibleInTeamWorkflow($user)->whereKey($ticket->id)->exists(), $user->username);
        }

        $this->assertFalse(Ticket::visibleInTeamWorkflow($this->outsider)->whereKey($ticket->id)->exists());

        $this->actingAs($this->outsider);
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertNotFound();
    }

    public function test_former_assignee_keeps_seeing_the_ticket(): void
    {
        $ticket = $this->openTicket();
        [$otherEmployee, $other] = $this->person();
        $this->team->members()->attach($otherEmployee->id);
        $workflow = app(TicketWorkflowService::class);

        $ticket = $workflow->assign($ticket, $otherEmployee, $this->supervisor);
        $workflow->assign($ticket, $this->tech->employee, $this->supervisor);
        $this->team->members()->detach($otherEmployee->id);

        $this->assertTrue(Ticket::visibleInTeamWorkflow($other)->whereKey($ticket->id)->exists());
    }

    public function test_company_scope_permission_shows_requests_of_own_company(): void
    {
        $company = Company::factory()->create();
        [, $colleague] = $this->person($company);
        [, $manager] = $this->person($company);
        $ticket = $this->openTicket($colleague);

        $this->assertFalse(Ticket::visibleInTeamWorkflow($manager)->whereKey($ticket->id)->exists());

        $manager->givePermissionTo('ticket.view.company');
        $this->assertTrue(Ticket::visibleInTeamWorkflow($manager->fresh())->whereKey($ticket->id)->exists());
    }

    public function test_view_all_permission_sees_every_team_ticket(): void
    {
        $ticket = $this->openTicket();
        $this->outsider->givePermissionTo('ticket.view.all');

        $this->assertTrue(Ticket::visibleInTeamWorkflow($this->outsider->fresh())->whereKey($ticket->id)->exists());
    }

    public function test_tabs_split_the_work_queue(): void
    {
        $ticket = $this->openTicket();

        $this->actingAs($this->tech);
        Livewire::test(ListTeamTickets::class)
            ->set('activeTab', 'team')
            ->assertCanSeeTableRecords([$ticket])
            ->set('activeTab', 'assigned')
            ->assertCanNotSeeTableRecords([$ticket]);

        $this->actingAs($this->requester);
        Livewire::test(ListTeamTickets::class)
            ->set('activeTab', 'created')
            ->assertCanSeeTableRecords([$ticket]);
    }

    public function test_rows_from_the_old_system_are_never_shown(): void
    {
        $archived = Ticket::factory()->create(['created_by' => $this->requester->id]);
        $ticket = $this->openTicket();
        $this->requester->givePermissionTo('ticket.view.all');

        Livewire::test(ListTeamTickets::class)
            ->set('activeTab', 'all')
            ->assertCanSeeTableRecords([$ticket])
            ->assertCanNotSeeTableRecords([$archived]);
        $this->get(TeamTicketResource::getUrl('view', ['record' => $archived]))->assertNotFound();
    }

    public function test_region_and_location_columns_can_be_shown(): void
    {
        $this->openTicket();

        $hiddenButToggleable = fn (Column $column): bool => $column->isToggleable() && $column->isToggledHiddenByDefault();

        Livewire::test(ListTeamTickets::class)
            ->assertTableColumnExists('area.name', $hiddenButToggleable)
            ->assertTableColumnExists('subArea.name', $hiddenButToggleable);
    }

    // ── Actions on the detail page ──────────────────────────────────────

    public function test_buttons_follow_the_role(): void
    {
        $ticket = $this->openTicket();

        $this->actingAs($this->requester);
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertActionHidden('assign')
            ->assertActionHidden('startWork')
            ->assertActionVisible('cancel');

        $this->actingAs($this->supervisor);
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('assign')
            ->assertActionVisible('reject')
            ->assertActionVisible('transfer')
            ->assertActionDoesNotExist('changePriority');

        $this->actingAs($this->tech);
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertActionHidden('assign')
            ->assertActionVisible('selfAssign');
    }

    public function test_full_flow_through_the_detail_page(): void
    {
        $ticket = $this->openTicket();

        $this->actingAs($this->supervisor);
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->callAction('assign', data: ['employee_id' => $this->tech->employee->id])
            ->assertHasNoActionErrors();
        $this->assertSame(TaskStatusEnum::ASSIGNED, $ticket->fresh()->status);

        $this->actingAs($this->tech);
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->callAction('startWork')
            ->callAction('resolve', data: ['note' => 'Toner değiştirildi.']);
        $this->assertSame(TaskStatusEnum::RESOLVED, $ticket->fresh()->status);

        $this->actingAs($this->requester);
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('rejectResolution')
            ->callAction('confirm');

        $ticket->refresh();
        $this->assertSame(TaskStatusEnum::CLOSED, $ticket->status);
        $this->assertSame('on_time', $ticket->currentCycle->outcome->value);
    }

    public function test_requester_rejects_the_resolution_from_the_page(): void
    {
        $workflow = app(TicketWorkflowService::class);
        $ticket = $workflow->resolve(
            $workflow->startWork($workflow->assign($this->openTicket(), $this->tech->employee, $this->supervisor), $this->tech),
            $this->tech,
        );

        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->callAction('rejectResolution', data: ['reason' => 'Hâlâ çıktı vermiyor.'])
            ->assertHasNoActionErrors();

        $this->assertSame(TaskStatusEnum::IN_PROGRESS, $ticket->fresh()->status);
    }

    public function test_sla_label_reads_as_time_left(): void
    {
        $ticket = $this->openTicket()->load('currentCycle');

        $label = TeamTicketResource::slaLabel($ticket);

        $this->assertStringEndsWith(__('ui.sla_due', ['time' => '']), $label.'');
        $this->assertStringNotContainsString('sonra', $label);
        $this->assertStringNotContainsString('önce', $label);
    }

    public function test_links_point_to_the_right_screen(): void
    {
        $ticket = $this->openTicket();

        $this->assertSame(url('/requests/'.$ticket->id), $ticket->panelUrl());

        // A note opens the page at "Hareketler".
        $data = (new TicketCommentNotification($ticket, $this->requester, 'Not'))->toDatabase($this->tech);
        $this->assertSame(url('/requests/'.$ticket->id).'#'.Ticket::SECTION_ACTIVITY, $data['actions'][0]['url']);
    }

    public function test_a_notice_opens_the_page_at_its_part(): void
    {
        $ticket = $this->openTicket();
        $url = fn (TeamTicketEventEnum $event): string => (new TeamTicketNotification($ticket, $event, ['database']))->toDatabase($this->tech)['actions'][0]['url'];
        $page = url('/requests/'.$ticket->id);

        $this->assertSame($page, $url(TeamTicketEventEnum::Opened));
        $this->assertSame($page, $url(TeamTicketEventEnum::Assigned));
        $this->assertSame($page.'#talep-hareketler', $url(TeamTicketEventEnum::Held));
        $this->assertSame($page.'#talep-onay', $url(TeamTicketEventEnum::ApprovalRequested));
        $this->assertSame($page.'#talep-sla', $url(TeamTicketEventEnum::SlaBreached));

        // The parts are there to land on.
        $this->get($page)->assertOk()
            ->assertSee('id="talep-hareketler"', false)
            ->assertSee('id="talep-sla"', false);
    }

    public function test_visits_are_recorded_and_listed_only_for_those_running_the_team(): void
    {
        $ticket = $this->openTicket();

        $this->actingAs($this->requester);
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()
            ->assertSee(__('ui.not_seen_by_team'))
            ->assertDontSee(__('ui.ticket_viewers'));

        $this->actingAs($this->tech);
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()->assertDontSee(__('ui.ticket_viewers'));
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk();

        $views = TicketView::query()->where('ticket_id', $ticket->id)->get()->keyBy('user_id');
        $this->assertSame(1, $views[$this->requester->id]->view_count);
        $this->assertSame(2, $views[$this->tech->id]->view_count);

        // The requester now learns the team has seen it, not who.
        $this->actingAs($this->requester);
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()
            ->assertSee(__('ui.seen_by_team', ['time' => $views[$this->tech->id]->first_viewed_at->translatedFormat('d M H:i')]))
            ->assertDontSee(__('ui.ticket_viewers'));

        $this->actingAs($this->supervisor);
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()
            ->assertSee(__('ui.ticket_viewers'))
            ->assertSee($this->tech->employee->name);

        // Beyond the team: only with the right ("Görüntüleyenleri görme").
        $this->tech->givePermissionTo(TicketViews::PERMISSION);
        $this->actingAs($this->tech->fresh());
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()->assertSee(__('ui.ticket_viewers'));

        // Gone after 90 days.
        $this->travel(91)->days();
        $this->artisan('system:prune')->assertSuccessful();
        $this->assertSame(0, TicketView::query()->count());
    }

    public function test_people_show_name_and_company_and_sla_targets_as_badges(): void
    {
        $ticket = $this->openTicket();

        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))
            ->assertOk()
            ->assertSee($this->team->supervisor->name)
            ->assertSee(__('ui.sla_target_response', ['time' => TeamTicketResource::humanMinutes(60)]))
            ->assertSee(__('ui.sla_target_resolution', ['time' => TeamTicketResource::humanMinutes(480)]));
    }

    public function test_detail_page_shows_sla_and_custom_fields(): void
    {
        $ticket = $this->openTicket();

        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))
            ->assertOk()
            ->assertSee('DMR-1001')
            ->assertSee(__('ui.sla_resolution'))
            ->assertSee(__('ui.sla_due', ['time' => '8 sa']))
            ->assertSee(__('ui.sla_used', ['percent' => 0]))
            ->assertSee(__('ui.request_in_pool'));
    }

    public function test_detail_page_shows_attachments_as_fixed_size_tiles(): void
    {
        Storage::fake('s3');
        $ticket = $this->openTicket();
        $ticket->addMedia(UploadedFile::fake()->image('sistem-odasi.png', 2400, 300))->toMediaCollection('task_attachments');
        $ticket->addMedia(UploadedFile::fake()->create('servis-formu.pdf', 50, 'application/pdf'))->toMediaCollection('task_attachments');

        $html = $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))
            ->assertOk()
            ->assertSee('sistem-odasi.png')
            ->assertSee('servis-formu.pdf')
            ->getContent();

        $this->assertSame(1, substr_count($html, 'alt="sistem-odasi.png"'), 'only the image gets a thumbnail');
        $this->assertStringContainsString('object-fit:contain', $html);
    }

    public function test_description_is_shown_framed_and_escaped(): void
    {
        $ticket = $this->openTicket();
        $ticket->update(['description' => 'Yazıcı <b>çalışmıyor</b>']);

        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))
            ->assertOk()
            ->assertDontSee('Yazıcı <b>çalışmıyor</b>', false)
            ->assertSee('Yazıcı &lt;b&gt;çalışmıyor&lt;/b&gt;', false);
    }

    public function test_supervisor_goes_back_to_the_list_after_a_transfer(): void
    {
        $ticket = $this->openTicket();
        $otherTeam = Team::factory()->create(['ticket_type_id' => $this->type->id]);

        $this->actingAs($this->supervisor);
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->callAction('transfer', ['team_id' => $otherTeam->id, 'reason' => 'Diğer ekibin işi.'])
            ->assertRedirect(TeamTicketResource::getUrl('index'));

        $this->assertSame($otherTeam->id, $ticket->fresh()->team_id);
    }

    public function test_the_subject_heads_the_page_and_the_description_stays_in_the_request(): void
    {
        $ticket = $this->openTicket();
        $ticket->update(['description' => 'Yazıcı çalışmıyor']);

        // No subject (an old request): no title, the description is in the request box.
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))
            ->assertOk()
            ->assertDontSee('<h2 style="margin:0;font-size:1.3rem', false)
            ->assertSee('class="rq-text"', false)
            ->assertSee('Yazıcı çalışmıyor');

        $ticket->update(['title' => 'Renkli yazıcı']);

        $html = $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))
            ->assertOk()
            ->assertSee('class="rq-text"', false)
            ->getContent();

        $this->assertMatchesRegularExpression('~<h2[^>]*>\s*Renkli yazıcı\s*</h2>~u', $html);
    }

    public function test_the_list_shows_the_subject_under_the_number_and_finds_it(): void
    {
        $this->actingAs($this->supervisor);
        $printer = $this->openTicket();
        $printer->update(['title' => 'Muhasebe yazıcısı çıktı vermiyor']);
        $other = $this->openTicket();
        $other->update(['title' => 'Monitör titriyor']);

        Livewire::test(ListTeamTickets::class)
            ->set('activeTab', 'all')
            ->assertSee('Muhasebe yazıcısı çıktı vermiyor')
            ->searchTable('yazıcısı')
            ->assertCanSeeTableRecords([$printer])
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_a_subject_field_of_a_type_becomes_the_requests_subject(): void
    {
        $this->type->update(['form_fields' => [
            ['key' => 'asset_no', 'label' => 'Demirbaş No', 'type' => FormFieldTypeEnum::Text->value],
            ['key' => 'konu', 'label' => 'Konu', 'type' => FormFieldTypeEnum::Text->value],
        ]]);
        $ticket = $this->openTicket();
        $ticket->update(['custom_fields' => ['asset_no' => 'DMR-1001', 'konu' => 'Yazıcı arızası']]);

        (require database_path('migrations/2026_12_18_020000_move_subject_fields_to_ticket_title.php'))->up();

        $ticket->refresh();
        $this->assertSame('Yazıcı arızası', $ticket->title);
        $this->assertSame(['asset_no' => 'DMR-1001'], $ticket->custom_fields);
        $this->assertSame(['asset_no'], collect($this->type->fresh()->form_fields)->pluck('key')->all());
    }

    // ── Notes: answers, corrections, the hold ───────────────────────────

    private function heldForRequester(): Ticket
    {
        $ticket = $this->openTicket();
        $workflow = app(TicketWorkflowService::class);
        $workflow->assign($ticket, $this->tech->employee, $this->supervisor);
        $workflow->startWork($ticket->fresh(), $this->tech);

        return $workflow->hold($ticket->fresh(), $this->tech, 'awaiting_requester', 'Yazıcının modelini yazar mısınız?');
    }

    public function test_the_requester_sees_the_question_in_view_and_answers_it(): void
    {
        $ticket = $this->heldForRequester();

        // Everybody sees why it waits; only the requester gets "Cevap Ver".
        $this->actingAs($this->tech);
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()
            ->assertSee(__('ui.hold_banner_others'))
            ->assertSee('Yazıcının modelini yazar mısınız?')
            ->assertDontSee("mountAction('answerHold')", false);

        $this->actingAs($this->requester);
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()
            ->assertSee(__('ui.hold_banner_requester'))
            ->assertSee("mountAction('answerHold')", false)
            // The bar that stays in view while the page scrolls.
            ->assertSee('position:fixed;left:50%;bottom:20px', false);

        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('answerHold')
            ->callAction('answerHold', ['note' => 'HP LaserJet M404.'])
            ->assertHasNoActionErrors();

        $ticket->refresh();
        $this->assertSame(TaskStatusEnum::IN_PROGRESS, $ticket->status);
        $answer = $ticket->statusHistories()->reorder()->where('note', 'HP LaserJet M404.')->sole();
        $this->assertNotNull($answer->parent_id);
        $this->assertStringContainsString('Yazıcının modelini yazar mısınız?', $answer->parent->note);

        // Answered: no question left on the page.
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()
            ->assertDontSee(__('ui.hold_banner_requester'));
    }

    public function test_a_plain_note_does_not_answer_the_hold(): void
    {
        $ticket = $this->heldForRequester();
        $this->actingAs($this->requester);

        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->callAction('addComment', ['note' => 'Bakıp yazacağım.'])
            ->assertHasNoActionErrors();

        $this->assertSame(TaskStatusEnum::ON_HOLD, $ticket->fresh()->status);
    }

    public function test_notes_are_answered_under_them_and_corrected_with_a_trace(): void
    {
        Notification::fake();
        $ticket = $this->openTicket();
        $note = app(TicketCommentService::class)->addComment($ticket, $this->requester, 'Yazıcı 2. katta.');

        // An answer goes under the note; its writer hears "notunuza cevap yazdı".
        $this->actingAs($this->supervisor);
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->callAction('replyNote', ['note' => 'Teşekkürler, ekip yolda.'], ['history' => $note->id])
            ->assertHasNoActionErrors();
        $answer = $note->replies()->sole();
        $this->assertSame('Teşekkürler, ekip yolda.', $answer->note);
        Notification::assertSentTo($this->requester, TicketCommentNotification::class, fn (TicketCommentNotification $n): bool => $n->answersReader);

        // Answering an answer joins the same thread (one level).
        $this->actingAs($this->requester);
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->callAction('replyNote', ['note' => 'Tamam.'], ['history' => $answer->id]);
        $this->assertSame(2, $note->replies()->count());

        // Answered notes are no longer corrected; one's own fresh one is.
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertActionHidden('editNote', ['history' => $note->id]);
        $own = app(TicketCommentService::class)->addComment($ticket, $this->requester, 'Yazcı');
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertActionHidden('editNote', ['history' => $answer->id])
            ->callAction('editNote', ['note' => 'Yazıcı'], ['history' => $own->id])
            ->assertHasNoActionErrors();
        $this->assertSame('Yazıcı', $own->fresh()->note);

        // "düzenlendi" for all; the earlier wording for the supervisor only.
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()
            ->assertSee(__('ui.note_edited'))
            ->assertDontSee('Önceki hali');
        $this->actingAs($this->supervisor);
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()
            ->assertSee('Önceki hali', false)
            ->assertSee('Yazcı');
    }

    public function test_an_old_resolution_note_is_not_shown_as_the_current_one(): void
    {
        $ticket = $this->openTicket();
        $workflow = app(TicketWorkflowService::class);
        $workflow->assign($ticket, $this->tech->employee, $this->supervisor);
        $workflow->startWork($ticket->fresh(), $this->tech);
        $ticket = $workflow->resolve($ticket->fresh(), $this->tech, 'Toner değiştirildi.');

        $this->actingAs($this->requester);
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()->assertSee(__('ui.resolution_notes'));

        $ticket = $workflow->rejectResolution($ticket->fresh(), $this->requester, 'Hâlâ çıktı vermiyor.');

        $this->assertNull($ticket->currentResolutionNote());
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()
            ->assertDontSee(__('ui.resolution_notes'))
            ->assertSee(__('ui.earlier_resolutions', ['count' => 1]))
            // Still in the history.
            ->assertSee('Toner değiştirildi.');

        // Resolved again: the current note, and a pointer to the earlier one.
        $ticket = $workflow->resolve($ticket->fresh(), $this->tech, 'Kartuş da değişti.');
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()
            ->assertSee('Kartuş da değişti.')
            ->assertSee(__('ui.earlier_resolutions', ['count' => 2]));
    }

    public function test_the_sla_says_why_its_time_started_again(): void
    {
        $other = Team::factory()->create(['ticket_type_id' => $this->type->id, 'supervisor_employee_id' => $this->supervisor->employee->id]);
        $ticket = $this->openTicket();
        $workflow = app(TicketWorkflowService::class);
        $ticket = $workflow->transfer($ticket, $other, $this->supervisor, 'Diğer ekibin işi.');
        $ticket = $workflow->transfer($ticket, $this->team, $this->supervisor, 'Geri geldi.');

        // Sent back while still "Açık": a transfer row, not a note.
        $row = $ticket->statusHistories()->reorder('id', 'desc')->first();
        $this->assertSame(TaskStatusEnum::OPEN, $row->from_status);
        $this->assertSame(TaskStatusEnum::OPEN, $row->to_status);
        $this->assertFalse($row->isComment());

        $this->actingAs($this->supervisor);
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()
            ->assertSee(__('ui.sla_cycle_no', ['no' => 3, 'why' => __('ui.sla_cycle_transfers', ['count' => 2])]))
            ->assertSee(__('ui.history_transfer'));
    }

    public function test_a_field_keeps_its_name_after_it_leaves_the_type(): void
    {
        $ticket = $this->openTicket();
        $this->assertSame(['asset_no' => 'Demirbaş No'], $ticket->fresh()->custom_field_labels);

        // Renamed: the new name shows.
        $this->type->update(['form_fields' => [['key' => 'asset_no', 'label' => 'Demirbaş Numarası', 'type' => 'text']]]);
        $this->assertSame('Demirbaş Numarası', $ticket->fresh()->customFieldRows()[0]['label']);

        // Removed: the name it was opened with, never the key.
        $this->type->update(['form_fields' => []]);
        $this->assertSame([['key' => 'asset_no', 'label' => 'Demirbaş No', 'value' => 'DMR-1001']], $ticket->fresh()->customFieldRows());
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))->assertOk()->assertSee('Demirbaş No')->assertDontSee('asset_no');

        // Opened before names were kept.
        $ticket->fresh()->forceFill(['custom_field_labels' => null])->save();
        $this->assertSame('Ek bilgi', $ticket->fresh()->customFieldRows()[0]['label']);
    }

    public function test_existing_requests_take_the_names_their_type_knows(): void
    {
        $ticket = $this->openTicket();
        $migration = require database_path('migrations/2026_12_25_090000_add_custom_field_labels_to_tickets_table.php');

        $migration->down();
        $migration->up();

        $this->assertSame(['asset_no' => 'Demirbaş No'], $ticket->fresh()->custom_field_labels);
    }
}
