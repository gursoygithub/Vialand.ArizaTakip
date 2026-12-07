<?php

namespace Database\Seeders;

use App\Enums\ActiveStatusEnum;
use App\Enums\FormFieldTypeEnum;
use App\Enums\HoldReasonEnum;
use App\Enums\LocationRequirementEnum;
use App\Enums\TaskPriorityEnum;
use App\Jobs\ProcessTeamTicketSla;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use App\Models\WorkCalendar;
use App\Services\MobileAccountService;
use App\Services\TicketWorkflowService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Demo data for the test environment: three request types and teams, their
 * SLAs, calendars and holidays, and requests in every stage.
 *
 * Only the people named here take part (demo data rule: nobody else gets a
 * notification). Each is matched by exact name among active personnel; a
 * missing or ambiguous name stops the seeder instead of picking someone.
 * Requests are opened by the system administrator. Idempotent: set-up is
 * matched by name, requests are created only once.
 *
 * php artisan db:seed --class=DemoRequestModelSeeder
 */
class DemoRequestModelSeeder extends Seeder
{
    /**
     * Team name => [type name, supervisor (exact HR name), calendar].
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const TEAMS = [
        'BT Destek Ekibi' => ['BT Destek', 'KEMAL MURAT DERVENT', 'Hafta içi 08:30-18:00'],
        'Teknik Arıza Ekibi' => ['Teknik Arıza', 'YUNUS BEL', '7/24 Kesintisiz'],
        'Diğer Talepler Ekibi' => ['Diğer Talep', 'MAHAMOUD BRAHIM ADOUM', 'Hafta içi 08:30-18:00'],
    ];

    /**
     * Resolve topics per request type (Talep Tipleri → Çözüm Konuları).
     *
     * @var array<string, array<int, string>>
     */
    private const TOPICS = [
        'BT Destek' => ['Bilgisayar', 'Yazıcı', 'Telefon', 'Ağ / İnternet', 'Yazılım / Hesap'],
        'Teknik Arıza' => ['Elektrik', 'Mekanik', 'Tesisat'],
        'Diğer Talep' => [],
    ];

    /**
     * Fixed-date national holidays. Religious holidays move every year and
     * must be entered from the official calendar.
     *
     * @var array<string, string>
     */
    private const HOLIDAYS = [
        '2027-01-01' => 'Yılbaşı',
        '2027-04-23' => 'Ulusal Egemenlik ve Çocuk Bayramı',
        '2027-05-01' => 'Emek ve Dayanışma Günü',
        '2027-05-19' => 'Atatürk\'ü Anma, Gençlik ve Spor Bayramı',
        '2027-07-15' => 'Demokrasi ve Millî Birlik Günü',
        '2027-08-30' => 'Zafer Bayramı',
        '2027-10-29' => 'Cumhuriyet Bayramı',
    ];

    public function run(): void
    {
        $people = $this->people();
        $calendars = $this->seedCalendars();
        $types = $this->seedTypes();

        foreach (self::HOLIDAYS as $date => $name) {
            Holiday::updateOrCreate(['date' => $date], ['name' => $name]);
        }

        $teams = [];

        foreach (self::TEAMS as $teamName => [$typeName, $supervisorName, $calendarName]) {
            $calendar = $calendars[$calendarName];

            $team = $teams[$teamName] = Team::updateOrCreate(
                ['name' => $teamName],
                [
                    'ticket_type_id' => $types[$typeName]->id,
                    'supervisor_employee_id' => $people[$supervisorName]->id,
                    'work_calendar_id' => $calendar->is_24_7 ? null : $calendar->id,
                    'allow_self_assign' => true,
                    'is_active' => true,
                ],
            );

            // Only the named people: the supervisor works the requests too.
            $team->members()->sync([]);

            foreach (TaskPriorityEnum::cases() as $priority) {
                [$response, $resolution] = Team::DEFAULT_SLA_MINUTES[$priority->value];

                $team->slaPolicies()->updateOrCreate(
                    ['priority' => $priority->value],
                    ['response_minutes' => $response, 'resolution_minutes' => $resolution, 'success_threshold' => 80],
                );
            }
        }

        $this->seedRequests($teams, $people);

        $this->command?->info('Demo hazır: '.count($types).' talep tipi, '.count($teams).' ekip, '
            .Ticket::query()->whereIn('team_id', collect($teams)->pluck('id'))->count().' talep.');
    }

    /**
     * The named people, matched exactly among active personnel.
     *
     * @return array<string, Employee>
     */
    private function people(): array
    {
        $people = [];

        foreach (self::TEAMS as [, $name]) {
            $matches = Employee::query()->where('status', ActiveStatusEnum::ACTIVE)->where('name', $name)->get();

            if ($matches->count() !== 1) {
                throw new RuntimeException("Demo: \"{$name}\" aktif personelde ".($matches->isEmpty() ? 'bulunamadı' : 'birden fazla').'; kimse tahmin edilmedi.');
            }

            $people[$name] = $matches->first();
        }

        return $people;
    }

    /**
     * Requests in every stage, opened by the system administrator; the steps
     * of the person working them are taken with their own account. Times are
     * spread over the last days so lists, SLAs and reports look real.
     *
     * @param  array<string, Team>  $teams
     * @param  array<string, Employee>  $people
     */
    private function seedRequests(array $teams, array $people): void
    {
        if (Ticket::query()->whereIn('team_id', collect($teams)->pluck('id'))->exists()) {
            $this->command?->warn('Demo talepleri zaten var; yeni talep eklenmedi.');

            return;
        }

        $admin = User::withoutGlobalScopes()->where('username', config('app.admin.username'))->firstOrFail();
        $workflow = app(TicketWorkflowService::class);
        $bt = $teams['BT Destek Ekibi'];
        $technical = $teams['Teknik Arıza Ekibi'];
        $other = $teams['Diğer Talepler Ekibi'];
        $murat = $people['KEMAL MURAT DERVENT'];
        $yunus = $people['YUNUS BEL'];
        $mahamoud = $people['MAHAMOUD BRAHIM ADOUM'];

        $accountOf = fn (Employee $employee): User => $employee->panelUser()
            ?? app(MobileAccountService::class)->userFor((string) $employee->tc_no);

        // Every moment is relative to when the seeder starts, never to the
        // previous step's moment.
        $start = CarbonImmutable::now();
        $at = function (string $when) use ($start): void {
            $moment = $start->modify($when);
            Carbon::setTestNow(Carbon::instance($moment));
            CarbonImmutable::setTestNow($moment);
        };

        $open = function (Team $team, TaskPriorityEnum $priority, string $text, array $fields, string $when) use ($workflow, $admin, $at): Ticket {
            $at($when);

            return $workflow->open($admin, $team, $priority, '<p>'.e($text).'</p>', $fields);
        };

        $assign = function (Ticket $ticket, Employee $employee, string $when) use ($workflow, $admin, $at): Ticket {
            $at($when);

            return $workflow->assign($ticket, $employee, $admin);
        };

        $topic = fn (Team $team, string $name): ?int => $team->topics()->where('name', $name)->value('id');

        try {
            auth()->setUser($admin);

            // BT Destek – every stage, Kemal Murat works them.
            $open($bt, TaskPriorityEnum::High, 'Muhasebe katındaki yazıcı kağıt sıkıştırıyor, çıktı alınamıyor.', ['device_kind' => 'Yazıcı', 'asset_no' => 'DMR-1042'], '-2 hours');

            $ticket = $open($bt, TaskPriorityEnum::Medium, 'Yeni başlayan personel için e-posta hesabı açılması gerekiyor.', ['device_kind' => 'Yazılım / Hesap'], '-1 day');
            $assign($ticket, $murat, '-20 hours');

            $ticket = $open($bt, TaskPriorityEnum::Medium, 'Toplantı odasındaki projeksiyon bilgisayara bağlanmıyor.', ['device_kind' => 'Bilgisayar'], '-27 hours');
            $ticket = $assign($ticket, $murat, '-26 hours');
            $at('-25 hours');
            $workflow->startWork($ticket, $accountOf($murat));

            $ticket = $open($bt, TaskPriorityEnum::Low, 'Satış ekibinin VPN bağlantısı sık sık kopuyor.', ['device_kind' => 'Ağ / İnternet'], '-3 days');
            $ticket = $assign($ticket, $murat, '-71 hours');
            $at('-70 hours');
            $ticket = $workflow->startWork($ticket, $accountOf($murat));
            // Resolved a few hours ago: still waiting for the requester (older
            // ones are closed automatically).
            $at('-3 hours');
            $workflow->resolve($ticket, $accountOf($murat), 'VPN istemcisi güncellendi, bağlantı ayarları yenilendi.', $topic($bt, 'Ağ / İnternet'));

            $ticket = $open($bt, TaskPriorityEnum::Medium, 'Kasa bilgisayarında klavye çalışmıyor.', ['device_kind' => 'Bilgisayar', 'asset_no' => 'DMR-0877'], '-5 days');
            $ticket = $assign($ticket, $murat, '-119 hours');
            $at('-118 hours');
            $ticket = $workflow->startWork($ticket, $accountOf($murat));
            $at('-116 hours');
            $ticket = $workflow->resolve($ticket, $accountOf($murat), 'Klavye değiştirildi.', $topic($bt, 'Bilgisayar'));
            $at('-4 days');
            $workflow->confirm($ticket, $admin, 5, 'Hızlı çözüldü, teşekkürler.');

            // Teknik Arıza – urgent breach, on hold, in progress; Yunus Bel.
            $open($technical, TaskPriorityEnum::Urgent, 'Ana giriş kapısının motoru çalışmıyor, kapı açık kaldı.', ['equipment' => 'Ana giriş kapısı', 'is_operation_stopped' => true], '-6 hours');

            $ticket = $open($technical, TaskPriorityEnum::High, 'Soğuk oda kompresörü aşırı ısınıyor.', ['equipment' => 'Soğuk oda kompresörü', 'is_operation_stopped' => false], '-2 days');
            $ticket = $assign($ticket, $yunus, '-47 hours');
            $at('-46 hours');
            $ticket = $workflow->startWork($ticket, $accountOf($yunus));
            $at('-45 hours');
            $workflow->hold($ticket, $accountOf($yunus), HoldReasonEnum::AwaitingParts, 'Kompresör rölesi sipariş edildi.');

            $ticket = $open($technical, TaskPriorityEnum::Medium, 'Otoparktaki aydınlatmaların yarısı yanmıyor.', ['equipment' => 'Otopark aydınlatması'], '-4 hours');
            $ticket = $assign($ticket, $yunus, '-3 hours');
            $at('-2 hours');
            $workflow->startWork($ticket, $accountOf($yunus));

            // Diğer Talep – open, cancelled, closed; Mahamoud.
            $open($other, TaskPriorityEnum::Low, 'Ofis için ikinci bir su sebili talep ediyoruz.', [], '-1 day');

            $ticket = $open($other, TaskPriorityEnum::Low, 'Toplantı salonuna beyaz tahta takılması.', [], '-3 days');
            $at('-2 days');
            $workflow->cancel($ticket, $admin, 'Talep sahibi vazgeçti.');

            $ticket = $open($other, TaskPriorityEnum::Medium, 'Yeni personel için masa ve sandalye ihtiyacı.', [], '-6 days');
            $ticket = $assign($ticket, $mahamoud, '-143 hours');
            $at('-142 hours');
            $ticket = $workflow->startWork($ticket, $accountOf($mahamoud));
            $at('-5 days');
            $ticket = $workflow->resolve($ticket, $accountOf($mahamoud), 'Masa ve sandalye teslim edildi.');
            $at('-4 days');
            $workflow->confirm($ticket, $admin, 4, null);
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
            auth()->forgetUser();
        }

        // Flag the deadlines already missed, as the 5-minute job would.
        app()->call([new ProcessTeamTicketSla, 'handle']);
    }

    /**
     * @return array<string, WorkCalendar>
     */
    private function seedCalendars(): array
    {
        $weekdays = fn (string $start, string $end): array => collect(range(1, 5))
            ->mapWithKeys(fn (int $day): array => [(string) $day => ['start' => $start, 'end' => $end]])
            ->all();

        return [
            'Hafta içi 08:30-18:00' => WorkCalendar::updateOrCreate(
                ['name' => 'Hafta içi 08:30-18:00'],
                ['is_24_7' => false, 'working_hours' => $weekdays('08:30', '18:00'), 'observes_holidays' => true, 'is_active' => true],
            ),
            '7/24 Kesintisiz' => WorkCalendar::updateOrCreate(
                ['name' => '7/24 Kesintisiz'],
                ['is_24_7' => true, 'working_hours' => null, 'observes_holidays' => false, 'is_active' => true],
            ),
        ];
    }

    /**
     * @return array<string, TicketType>
     */
    private function seedTypes(): array
    {
        $definitions = [
            'BT Destek' => [
                'icon' => 'heroicon-o-computer-desktop',
                'color' => 'info',
                'location_requirement' => LocationRequirementEnum::Optional,
                'description' => 'Bilgisayar, yazıcı, ağ ve yazılım talepleri.',
                'form_fields' => [
                    ['key' => 'device_kind', 'label' => 'Konu', 'type' => FormFieldTypeEnum::Select->value, 'required' => true, 'options' => ['Bilgisayar', 'Yazıcı', 'Telefon', 'Ağ / İnternet', 'Yazılım / Hesap'], 'help' => null],
                    ['key' => 'asset_no', 'label' => 'Demirbaş No', 'type' => FormFieldTypeEnum::Text->value, 'required' => false, 'options' => [], 'help' => 'Cihazın üzerindeki etiket numarası'],
                ],
            ],
            'Teknik Arıza' => [
                'icon' => 'heroicon-o-wrench-screwdriver',
                'color' => 'danger',
                'location_requirement' => LocationRequirementEnum::Optional,
                'description' => 'Ekipman, tesis ve altyapı arızaları.',
                'form_fields' => [
                    ['key' => 'equipment', 'label' => 'Arızalı Ekipman / Ünite', 'type' => FormFieldTypeEnum::Text->value, 'required' => true, 'options' => [], 'help' => null],
                    ['key' => 'is_operation_stopped', 'label' => 'Operasyon durdu mu?', 'type' => FormFieldTypeEnum::Checkbox->value, 'required' => false, 'options' => [], 'help' => null],
                ],
            ],
            'Diğer Talep' => [
                'icon' => 'heroicon-o-inbox',
                'color' => 'gray',
                'location_requirement' => LocationRequirementEnum::Optional,
                'description' => 'Diğer başlıklara girmeyen talepler.',
                'form_fields' => [],
            ],
        ];

        $types = [];
        $order = 0;

        foreach ($definitions as $name => $attributes) {
            $types[$name] = TicketType::updateOrCreate(
                ['name' => $name],
                $attributes + ['is_active' => true, 'sort_order' => $order += 10],
            );

            foreach (self::TOPICS[$name] ?? [] as $index => $topic) {
                $types[$name]->topics()->firstOrCreate(['name' => $topic], ['sort_order' => $index + 1]);
            }
        }

        return $types;
    }
}
