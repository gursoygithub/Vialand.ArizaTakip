<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\FormFieldTypeEnum;
use App\Enums\LocationRequirementEnum;
use App\Enums\TaskPriorityEnum;
use App\Filament\Pages\SystemStatus as SystemStatusPage;
use App\Filament\Pages\TeamPerformanceReport;
use App\Filament\Resources\EmployeeResource;
use App\Filament\Resources\EmployeeResource\Pages\ViewEmployee;
use App\Filament\Widgets\SystemStatus;
use App\Jobs\ProcessTeamTicketSla;
use App\Models\Employee;
use App\Models\OrgUnit;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\DelegationService;
use App\Services\FcmService;
use App\Services\TeamPerformanceService;
use App\Services\TicketActionRules;
use App\Services\TicketCommentService;
use App\Services\TicketViews;
use App\Services\TicketWorkflowService;
use App\Settings\GeneralSettings;
use App\Support\CompanyEmail;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Who may do what on a request, for every kind of person, as one table.
 * The table below is the agreed one: a change of any right (on purpose or
 * by accident) turns this test red until the table is updated with it.
 * MATRIX_DUMP=1 writes the table as it is now (storage/app/permission-matrix.json).
 */
class PermissionMatrixTest extends TestCase
{
    use RefreshDatabase;

    /**
     * People (columns), in the order of the table.
     *
     * @var array<string, string>
     */
    public const PEOPLE = [
        'requester' => 'Talep sahibi',
        'assignee' => 'Talebi tutan (atanan)',
        'member' => 'Ekip üyesi',
        'supervisor' => 'Ekip amiri',
        'd_assign' => 'Vekil: Atama ve devretme',
        'd_transfer' => 'Vekil: Başka ekibe aktarma',
        'd_reject' => 'Vekil: Reddetme',
        'd_cancel' => 'Vekil: İptal etme',
        'd_exemption' => 'Vekil: SLA muafiyeti isteme',
        'd_report' => 'Vekil: Performans raporu',
        'cc' => 'Bilgi verilecek kişi (CC)',
        'approver' => 'Onaycı (İK yöneticisi)',
        'd_approval' => 'Vekil: Talep onayı',
        'override' => 'Yönetici müdahalesi yetkisi',
        'staff' => 'Tüm personeli görme yetkisi',
        'all_tickets' => 'Tüm talepleri görme yetkisi',
        'admin' => 'Sistem yöneticisi',
        'outsider' => 'İlgisiz çalışan',
    ];

    /**
     * Steps (rows): label, the request's state, what is checked.
     *
     * @var array<int, array{0: string, 1: string, 2: string}>
     */
    public const STEPS = [
        ['Talebi görme', 'open', 'view'],
        ['Talebi görme (yönetici onayı beklerken)', 'approval', 'view'],
        ['Üzerime Al', 'open', TicketActionRules::SELF_ASSIGN],
        ['Ata', 'open', TicketActionRules::ASSIGN],
        ['İşleme Al', 'assigned', TicketActionRules::START_WORK],
        ['Devret (başkasına ata)', 'work', TicketActionRules::ASSIGN],
        ['Beklet', 'work', TicketActionRules::HOLD],
        ['Devam Et', 'hold', TicketActionRules::RESUME],
        ['Cevap Ver (bilgi bekleniyorken)', 'hold', 'answer_hold'],
        ['Çözüldü Yap', 'work', TicketActionRules::RESOLVE],
        ['Havuza Bırak', 'work', TicketActionRules::RELEASE],
        ['Başka Ekibe Aktar', 'work', TicketActionRules::TRANSFER],
        ['Başka Ekibe Aktar (beklemede)', 'hold', TicketActionRules::TRANSFER],
        ['Reddet', 'open', TicketActionRules::REJECT],
        ['İptal Et (iş başlamadan)', 'open', TicketActionRules::CANCEL],
        ['İptal Et (iş başladıktan sonra)', 'work', TicketActionRules::CANCEL],
        ['SLA Muafiyeti İste (süre aşılmışken)', 'late', TicketActionRules::REQUEST_EXEMPTION],
        ['Not Ekle', 'work', TicketActionRules::COMMENT],
        ['Yanıtla', 'work', 'reply'],
        ['Bilgilendirilecek Kişi Ekle', 'work', TicketActionRules::ADD_WATCHERS],
        ['Bilgilendirilecek Kişiyi Çıkar', 'work', TicketActionRules::REMOVE_WATCHER],
        ['Onayla (çözümü)', 'resolved', TicketActionRules::CONFIRM],
        ['Çözülmedi', 'resolved', TicketActionRules::REJECT_RESOLUTION],
        ['Yeniden Aç', 'closed', TicketActionRules::REOPEN],
        ['Onayla (yönetici onayı)', 'approval', TicketActionRules::APPROVE],
        ['Reddet (yönetici onayı)', 'approval', TicketActionRules::DECLINE_APPROVAL],
        ['Onaycı Adına Karar Ver', 'approval', TicketActionRules::OVERRIDE_APPROVAL],
        ['İptal Et (onay beklerken)', 'approval', TicketActionRules::CANCEL],
        ['Görüntüleyenler kartı', 'work', 'viewers'],
        ['Düzenlenmiş notların eski hali', 'work', 'revisions'],
        ['SLA iç bilgileri (muafiyet, kişinin süresi)', 'work', 'internals'],
        ['Ekip Performans Raporu', 'work', 'report'],
        ['Personel sayfasını açma (talebi tutanın)', 'work', 'person'],
        ['Kişinin performansını görme (talebi tutanın)', 'work', 'performance'],
        ['Telefon numarasını görme (talebi tutanın)', 'work', 'phone'],
        ['Sistem Durumu sayfası ve ana sayfadaki satırı', 'work', 'system'],
    ];

    /**
     * The agreed table: step label → who may.
     *
     * @var array<string, array<int, string>>
     */
    public const AGREED = [
        'Talebi görme' => ['requester', 'assignee', 'member', 'supervisor', 'd_assign', 'd_transfer', 'd_reject', 'd_cancel', 'd_exemption', 'cc', 'all_tickets', 'admin'],
        'Talebi görme (yönetici onayı beklerken)' => ['requester', 'cc', 'approver', 'd_approval', 'override', 'all_tickets', 'admin'],
        'Üzerime Al' => ['assignee', 'member', 'supervisor'],
        'Ata' => ['supervisor', 'd_assign', 'admin'],
        'İşleme Al' => ['assignee'],
        'Devret (başkasına ata)' => ['supervisor', 'd_assign', 'admin'],
        'Beklet' => ['assignee'],
        'Devam Et' => ['assignee', 'supervisor', 'd_assign', 'admin'],
        'Cevap Ver (bilgi bekleniyorken)' => ['requester'],
        'Çözüldü Yap' => ['assignee'],
        'Havuza Bırak' => ['assignee', 'supervisor', 'd_assign', 'admin'],
        'Başka Ekibe Aktar' => ['supervisor', 'd_transfer', 'admin'],
        'Başka Ekibe Aktar (beklemede)' => ['supervisor', 'd_transfer', 'admin'],
        'Reddet' => ['supervisor', 'd_reject', 'admin'],
        'İptal Et (iş başlamadan)' => ['requester', 'supervisor', 'd_cancel', 'admin'],
        'İptal Et (iş başladıktan sonra)' => ['supervisor', 'd_cancel', 'admin'],
        'SLA Muafiyeti İste (süre aşılmışken)' => ['assignee', 'supervisor', 'd_exemption', 'admin'],
        'Not Ekle' => ['requester', 'assignee', 'supervisor', 'd_assign', 'd_transfer', 'd_reject', 'd_cancel', 'd_exemption', 'cc', 'admin'],
        'Yanıtla' => ['requester', 'assignee', 'supervisor', 'd_assign', 'd_transfer', 'd_reject', 'd_cancel', 'd_exemption', 'cc', 'admin'],
        'Bilgilendirilecek Kişi Ekle' => ['requester', 'assignee', 'supervisor', 'admin'],
        'Bilgilendirilecek Kişiyi Çıkar' => ['requester', 'supervisor', 'admin'],
        'Onayla (çözümü)' => ['requester'],
        'Çözülmedi' => ['requester'],
        'Yeniden Aç' => ['requester'],
        'Onayla (yönetici onayı)' => ['approver', 'd_approval'],
        'Reddet (yönetici onayı)' => ['approver', 'd_approval'],
        'Onaycı Adına Karar Ver' => ['override', 'admin'],
        'İptal Et (onay beklerken)' => ['requester', 'admin'],
        'Görüntüleyenler kartı' => ['supervisor', 'd_assign', 'd_transfer', 'd_reject', 'd_cancel', 'd_exemption', 'admin'],
        'Düzenlenmiş notların eski hali' => ['supervisor', 'd_assign', 'd_transfer', 'd_reject', 'd_cancel', 'd_exemption', 'admin'],
        'SLA iç bilgileri (muafiyet, kişinin süresi)' => ['assignee', 'member', 'supervisor', 'd_assign', 'd_transfer', 'd_reject', 'd_cancel', 'd_exemption', 'all_tickets', 'admin'],
        'Ekip Performans Raporu' => ['supervisor', 'd_report', 'admin'],
        'Personel sayfasını açma (talebi tutanın)' => ['supervisor', 'staff', 'admin'],
        'Kişinin performansını görme (talebi tutanın)' => ['supervisor', 'admin'],
        'Telefon numarasını görme (talebi tutanın)' => ['admin'],
        'Sistem Durumu sayfası ve ana sayfadaki satırı' => ['admin'],
    ];

    /** @var array<string, User> */
    private array $people = [];

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00:00'));
        Notification::fake();
        $this->seed(PermissionSeeder::class);
        $this->mock(FcmService::class, fn (MockInterface $mock) => $mock->shouldReceive('sendToUser', 'sendToUsers')->andReturnNull());
        Role::findOrCreate('super_admin', 'web');

        $top = $this->unit('GENEL MÜDÜRLÜK');
        $accounting = $this->unit('MUHASEBE', $top);
        $it = $this->unit('BT', $top);

        $p = &$this->people;
        $p['requester'] = $this->account($accounting, 'TALEP SAHİBİ');
        $p['approver'] = $this->account($accounting, 'MUHASEBE ŞEFİ', true);
        $p['supervisor'] = $this->account($it, 'BT AMİRİ', true);
        $p['assignee'] = $this->account($it, 'ATANAN KİŞİ');
        $p['member'] = $this->account($it, 'EKİP ÜYESİ');

        foreach (['d_assign', 'd_transfer', 'd_reject', 'd_cancel', 'd_exemption', 'd_report', 'd_approval', 'cc', 'override', 'staff', 'all_tickets', 'admin', 'outsider'] as $key) {
            $p[$key] = $this->account($top, mb_strtoupper(str_replace('_', ' ', $key)));
        }

        $p['override']->givePermissionTo(ApprovalService::PERMISSION_OVERRIDE);
        foreach (['view_any_employee', 'view_employee', 'view_all_employees', 'ticket.view.all'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $p['staff']->givePermissionTo('view_any_employee', 'view_employee', 'view_all_employees');
        $p['all_tickets']->givePermissionTo('ticket.view.all');
        $p['admin']->assignRole('super_admin');

        $type = TicketType::factory()->create([
            'name' => 'BT Destek',
            'location_requirement' => LocationRequirementEnum::Hidden,
            'approval_levels' => 0,
            'form_fields' => [[
                'key' => 'topic', 'label' => 'Seçim', 'type' => FormFieldTypeEnum::Select->value, 'required' => true,
                'options' => ['Donanım', 'Yetki'],
                'approval_options_1' => ['Yetki'],
            ]],
        ]);
        $this->team = Team::factory()->create([
            'ticket_type_id' => $type->id,
            'supervisor_employee_id' => $p['supervisor']->employee->id,
            'allow_self_assign' => true,
        ]);
        $this->team->members()->attach([$p['assignee']->employee->id, $p['member']->employee->id]);

        $p['supervisor']->givePermissionTo(DelegationService::PERMISSION_GRANT);
        $p['approver']->givePermissionTo(DelegationService::PERMISSION_GRANT);
        // One delegate per right; the per-person limit is not what is checked here.
        $settings = app(GeneralSettings::class);
        $settings->max_active_delegations = 20;
        $settings->save();
        $delegations = app(DelegationService::class);
        foreach ([
            'd_assign' => DelegationService::ASSIGN,
            'd_transfer' => DelegationService::TRANSFER,
            'd_reject' => DelegationService::REJECT,
            'd_cancel' => DelegationService::CANCEL,
            'd_exemption' => DelegationService::REQUEST_EXEMPTION,
            'd_report' => DelegationService::VIEW_REPORT,
        ] as $key => $right) {
            $delegations->grant($p['supervisor'], ['delegate_employee_id' => $p[$key]->employee->id, 'rights' => [$right], 'team_ids' => [$this->team->id]]);
        }
        $delegations->grant($p['approver'], ['delegate_employee_id' => $p['d_approval']->employee->id, 'rights' => [DelegationService::APPROVE_REQUESTS]]);

        // A delegation starts "now": a step checked within the same second
        // could find it not started yet.
        $this->travel(1)->minute();
    }

    public function test_who_may_do_what_is_the_agreed_table(): void
    {
        $table = $this->table();

        if (getenv('MATRIX_DUMP')) {
            file_put_contents(storage_path('app/permission-matrix.json'), json_encode([
                'people' => self::PEOPLE,
                'steps' => array_map(fn (array $step): array => ['label' => $step[0], 'state' => $step[1]], self::STEPS),
                'table' => $table,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $this->markTestSkipped('Table written to storage/app/permission-matrix.json');
        }

        foreach ($table as $label => $who) {
            $this->assertSame(self::AGREED[$label] ?? null, $who, "Yetki tablosu değişti: \"{$label}\"");
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function table(): array
    {
        $tickets = $this->tickets();
        $table = [];

        foreach (self::STEPS as [$label, $state, $check]) {
            $table[$label] = [];

            foreach ($this->people as $key => $user) {
                $this->app->forgetScopedInstances();
                $ticket = $tickets[$state]->fresh();

                if ($this->may($check, $ticket, $user)) {
                    $table[$label][] = $key;
                }
            }

            $table[$label] = array_values(array_intersect(array_keys(self::PEOPLE), $table[$label]));
        }

        return $table;
    }

    private function may(string $check, Ticket $ticket, User $user): bool
    {
        // The screens ask the signed-in user.
        auth()->setUser($user);

        return match ($check) {
            'view' => Ticket::query()->visibleInTeamWorkflow($user)->whereKey($ticket->id)->exists(),
            'answer_hold' => app(TicketCommentService::class)->mayAnswerHold($ticket, $user),
            'reply' => app(TicketCommentService::class)->mayReply($ticket->statusHistories()->reorder('id', 'desc')->whereNotNull('note')->firstOrFail(), $user),
            'viewers' => app(TicketViews::class)->mayList($ticket, $user),
            'revisions' => app(TicketCommentService::class)->maySeeRevisions($ticket, $user),
            'internals' => app(TicketWorkflowService::class)->seesTeamInternals($ticket, $user),
            'report' => TeamPerformanceReport::canAccess(),
            'system' => SystemStatus::canView() && SystemStatusPage::canAccess(),
            'person' => EmployeeResource::canView($this->people['assignee']->employee),
            'phone' => EmployeeResource::canView($this->people['assignee']->employee) && ViewEmployee::maySeePhones(),
            'performance' => EmployeeResource::canView($this->people['assignee']->employee)
                && in_array($this->team->id, app(TeamPerformanceService::class)->reportTeamIds($user), true),
            default => app(TicketActionRules::class)->allows($check, $ticket, $user),
        };
    }

    /**
     * One request in each state the steps are checked in.
     *
     * @return array<string, Ticket>
     */
    private function tickets(): array
    {
        $p = $this->people;
        $workflow = fn (): TicketWorkflowService => tap(app(TicketWorkflowService::class), fn () => $this->app->forgetScopedInstances());
        $open = fn (string $topic): Ticket => $workflow()->open($p['requester'], $this->team, TaskPriorityEnum::Medium, 'Bilgisayar açılmıyor, bakılması lazım.', ['topic' => $topic], [], [$p['cc']->employee->id]);

        $assigned = fn (): Ticket => $workflow()->assign($open('Donanım'), $p['assignee']->employee, $p['supervisor']);
        $work = function () use ($assigned, $workflow, $p): Ticket {
            $ticket = $workflow()->startWork($assigned(), $p['assignee']);
            app(TicketCommentService::class)->addComment($ticket, $p['requester'], 'Acil olursa sevinirim.');

            return $ticket->fresh();
        };
        $resolved = fn (): Ticket => $workflow()->resolve($work(), $p['assignee'], 'Kablo değiştirildi.');

        // Past its deadline (the SLA job marks the breach), built last: the
        // clock is moved on for it.
        $late = $work();
        $this->travel(60)->days();
        app()->call([new ProcessTeamTicketSla, 'handle']);

        return [
            'late' => $late->fresh(),
            'open' => $open('Donanım'),
            'assigned' => $assigned(),
            'work' => $work(),
            'hold' => $workflow()->hold($work(), $p['assignee'], 'awaiting_requester', 'Hangi bilgisayar?'),
            'resolved' => $resolved(),
            'closed' => $workflow()->confirm($resolved(), $p['requester']),
            'approval' => $open('Yetki'),
        ];
    }

    private function unit(string $name, ?OrgUnit $parent = null): OrgUnit
    {
        return OrgUnit::create(['node_id' => (string) Str::uuid(), 'parent_node_id' => $parent?->node_id, 'name' => $name, 'hr_event_at' => '2026-12-01 10:00:00.000000']);
    }

    private function account(OrgUnit $unit, string $name, bool $manager = false): User
    {
        $email = Str::uuid().'@'.CompanyEmail::domains()[0];
        Employee::factory()->create(['name' => $name, 'email' => $email, 'status' => ActiveStatusEnum::ACTIVE, 'organization_assignments' => [
            ['organizationNodeId' => $unit->node_id, 'isManager' => $manager, 'startDate' => '2020-01-01', 'endDate' => ''],
        ]]);
        $user = User::factory()->create(['email' => $email, 'name' => $name, 'username' => 'u'.fake()->unique()->numerify('#######')]);
        $user->givePermissionTo(['view_any_team::ticket', 'view_team::ticket', 'create_team::ticket']);

        return $user;
    }
}
