<?php

namespace App\Console\Commands;

use App\Enums\ActiveStatusEnum;
use App\Enums\LocationRequirementEnum;
use App\Filament\Resources\TeamResource;
use App\Models\Area;
use App\Models\Company;
use App\Models\Employee;
use App\Models\OrgUnit;
use App\Models\SubArea;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use App\Models\WorkCalendar;
use App\Services\OrgUnitService;
use App\Services\SupervisorRoleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The request types, teams and park locations the system starts with:
 * Vialand Tema Park technical (the teams of the old arıza takip system),
 * the two shopping centres' technical departments and IT. Teams take their
 * members from HR units (OrgUnitService) and run around the clock until
 * shifts are brought in.
 *
 * Safe to repeat: what exists is left as an admin may have changed it; only
 * what is missing is added.
 */
class InstallDefinitionsCommand extends Command
{
    protected $signature = 'definitions:install
        {--retire-others : Burada tanımlı olmayan ekip ve talep tiplerini pasife alır (test sitesindeki örnekler için)}';

    protected $description = 'Talep tiplerini, ekipleri ve Tema Park lokasyonlarını kurar';

    /**
     * Name => description, icon, colour, location when opening, location when
     * resolving, order, resolve topics.
     *
     * @var array<string, array{description: string, icon: string, color: string, location: LocationRequirementEnum, resolve_location: LocationRequirementEnum, sort: int, topics: array<int, string>}>
     */
    private const TYPES = [
        'Tema Park Teknik Arıza' => [
            'description' => 'Vialand Tema Park: inşaat, elektrik, mekanik, peyzaj, ünite bakımı ve görsel işleri.',
            'icon' => 'heroicon-o-wrench-screwdriver',
            'color' => 'danger',
            'location' => LocationRequirementEnum::Required,
            'resolve_location' => LocationRequirementEnum::Hidden,
            'sort' => 10,
            'topics' => ['Aydınlatma', 'Elektrik pano / priz / kablo', 'Turnike', 'Kamera / ses sistemi', 'Su tesisatı / WC', 'Klima / ısıtma', 'Zemin / ahşap', 'Boya', 'Kapı / kilit', 'Tabela / görsel', 'Ünite / oyun', 'Bitki / budama', 'Ot / çim / çevre', 'Diğer'],
        ],
        'AVM Teknik Arıza' => [
            'description' => 'Venezia ve Vialand AVM: elektrik, mekanik ve inşaat arızaları.',
            'icon' => 'heroicon-o-building-office-2',
            'color' => 'warning',
            'location' => LocationRequirementEnum::Optional,
            'resolve_location' => LocationRequirementEnum::Hidden,
            'sort' => 20,
            'topics' => ['Aydınlatma', 'Elektrik pano / priz / kablo', 'Su tesisatı / WC', 'Klima / ısıtma', 'Asansör / yürüyen merdiven', 'Zemin / duvar / tavan', 'Kapı / kilit', 'Diğer'],
        ],
        'BT Destek' => [
            'description' => 'Bilgisayar, yazıcı, ağ, hesap ve yazılım talepleri.',
            'icon' => 'heroicon-o-computer-desktop',
            'color' => 'info',
            'location' => LocationRequirementEnum::Hidden,
            'resolve_location' => LocationRequirementEnum::Hidden,
            'sort' => 30,
            'topics' => ['Bilgisayar', 'Yazıcı', 'Ağ / İnternet', 'Hesap / şifre', 'Yazılım / ERP', 'Diğer'],
        ],
    ];

    /**
     * Team => its type, supervisor (exact HR name), HR units (node ids, the
     * same on every site because they come from HR) and people added by hand
     * on top (the shopping centres' deputy technical manager and field
     * chief, who answer for every discipline).
     *
     * @var array<string, array{type: string, supervisor: string, units: array<int, string>, members?: array<int, string>}>
     */
    private const TEAMS = [
        'Tema Park İnşaat' => ['type' => 'Tema Park Teknik Arıza', 'supervisor' => 'GÜVEN KILIÇ', 'units' => ['01a1c528-2622-79d8-9739-d339f44efa3f']],
        'Tema Park Elektrik' => ['type' => 'Tema Park Teknik Arıza', 'supervisor' => 'MESUT GÜNDOĞAN', 'units' => ['01a1cde3-0b1e-7633-a1d0-a1d44e59a80a']],
        'Tema Park Mekanik' => ['type' => 'Tema Park Teknik Arıza', 'supervisor' => 'BAYRAM AKTAŞ', 'units' => ['01a1cde3-9c71-791c-944c-a0d16ab2a351']],
        'Tema Park Peyzaj' => ['type' => 'Tema Park Teknik Arıza', 'supervisor' => 'HÜSEYİN ALP AKSU', 'units' => ['01a1cde4-0853-7a46-9936-85f6e9580274']],
        'Tema Park Ünite Bakımı' => ['type' => 'Tema Park Teknik Arıza', 'supervisor' => 'TOKAY PARTLAK', 'units' => ['01a1cddf-5dfc-791e-a5c4-1e0bc40cace6']],
        'Tema Park Görsel' => ['type' => 'Tema Park Teknik Arıza', 'supervisor' => 'NÜLİFER YAYLAGÜL ÖZÇELİK', 'units' => ['01a1c581-e626-79b4-849c-2853078d54f7']],
        'Venezia AVM Elektrik' => ['type' => 'AVM Teknik Arıza', 'supervisor' => 'FATİH MEYDAN', 'units' => ['01a1ca42-1383-748c-93b1-61b466848107'], 'members' => ['MUAMMER KÜLCÜ', 'FERHAT GÜNEY']],
        'Venezia AVM Mekanik' => ['type' => 'AVM Teknik Arıza', 'supervisor' => 'HALİM SEDEF', 'units' => ['01a1ca42-594d-7830-8ae6-56e780f8cc47'], 'members' => ['MUAMMER KÜLCÜ', 'FERHAT GÜNEY']],
        'Venezia AVM İnşaat' => ['type' => 'AVM Teknik Arıza', 'supervisor' => 'AHMET KOCAALİ', 'units' => ['01a1ca42-8f42-73d4-8722-ce63e109c214'], 'members' => ['MUAMMER KÜLCÜ', 'FERHAT GÜNEY']],
        'Vialand AVM Elektrik' => ['type' => 'AVM Teknik Arıza', 'supervisor' => 'ERTAN GÜZELSU', 'units' => ['01a1cbbf-9e5a-76e4-8960-5b37f034144c'], 'members' => ['TARIK GÖZERİ', 'EREN ÖZYURT']],
        'Vialand AVM Mekanik' => ['type' => 'AVM Teknik Arıza', 'supervisor' => 'VEDAT TEZCAN', 'units' => ['01a1cbbf-e267-79c3-8a65-5684ab76673d'], 'members' => ['TARIK GÖZERİ', 'EREN ÖZYURT']],
        'Vialand AVM İnşaat' => ['type' => 'AVM Teknik Arıza', 'supervisor' => 'YAHYA AKGÜN', 'units' => ['01a1cbc0-23db-7c41-854d-61cef335b0df'], 'members' => ['TARIK GÖZERİ', 'EREN ÖZYURT']],
        'BT Sistem Destek' => ['type' => 'BT Destek', 'supervisor' => 'ANIL HEKİMOĞLU', 'units' => ['4668113c-1895-4576-b673-fe8add531335']],
        'BT Yazılım' => ['type' => 'BT Destek', 'supervisor' => 'HÜSEYİN TÖREMEN', 'units' => ['b709caac-58b5-4fc5-b075-ab19bd290f20']],
        'BT ERP' => ['type' => 'BT Destek', 'supervisor' => 'FATİH SÖYLER', 'units' => ['7aa72e5e-985c-4e00-916b-be5105543181']],
    ];

    /**
     * Company (HR name) => area => locations. Tema Park: the old arıza takip
     * system's places, cleaned of tests and duplicates.
     *
     * @var array<string, array<string, array<int, string>>>
     */
    private const AREAS = [
        'VIALAND EĞLENCE' => [
            '1. Bölge' => ['Aladdin', 'Atlı Karınca', 'Bir Zamanlar İstanbul', 'Bulut Ekspres', 'Çıkış Mağaza', 'Mescit', 'Minik Kaşifler', 'Nefeskesen', 'Şato Mağaza'],
            '2. Bölge' => ['Adalet Kulesi', 'Fatih\'in Rüyası', 'Kantar', 'King Kong', 'Merdivenler', 'Revir', 'Saray Salıncağı', 'Viking Burger', 'WC'],
            '3. Bölge' => ['360 Plus', 'Angry Birds', 'Angry Birds Mağaza', 'Ayı ile Sincap', 'Bloom Cafe', 'Burger King', 'Burger King Yanı WC', 'Çılgın Nehir', 'Jet Ski', 'Macera Adası', 'Maceraperest', 'Merdivenler', 'Panayır', 'Vialand Store Pop Shop', 'ViaLounge', 'Viking', 'Viking Karnaval', 'Yaban Arısı'],
            '4. Bölge' => ['4. Bölge Genel', 'Arama Noktası', 'Ekspres Durağı', 'Mescit', 'Ofisler', 'Sahne', 'Servis Yolu', 'Şelale', 'Turnikeler'],
            'Şato' => ['Merdivenler', 'Şato Çevresi', 'Şato İçi', 'Şato Mağaza', 'Yangın Merdiveni'],
            'Parkur' => ['Ağ Parkuru', 'Ağ Trambolin', 'Parkur Genel', 'Parkur WC', 'Tırmanma Duvarı', 'Tubby Slide', 'Yüksek İp Parkuru'],
            'Oyun Dünyası' => ['Bereket Döner', 'Cesur Sürücüler', 'Çarpışan Arabalar', 'Gelin Oynayalım', 'Kahraman İtfaiyeciler', 'Küçük Madenciler', 'Mini Mini Bus', 'Neşeli Çiftlik', 'Oyun Dünyası', 'Seyir Terası', 'Sihirli Oda', 'Uçan Çocuklar'],
            'İdari Ofisler' => ['Servis Alanı', 'Vardiya Ofisi', 'Yemekhane'],
            'Park Geneli' => ['Park Geneli', 'Park Geneli WC'],
            'Şato Gişe' => ['Gişe Arkası', 'Gişe Kuyruk'],
            'A Kapı' => ['A Kapı', 'A Kapı Gişe'],
        ],
        'MEGA AVM' => [
            'Venezia AVM' => [],
            'Vialand AVM' => [],
        ],
    ];

    /**
     * @var array<int, string>
     */
    private array $problems = [];

    public function handle(OrgUnitService $units): int
    {
        $admin = User::withoutGlobalScopes()->where('username', config('app.admin.username'))->first();

        if ($admin === null) {
            $this->components->error('Sistem yöneticisi (SA) bulunamadı; önce kurulumu tamamlayın.');

            return self::FAILURE;
        }

        // Author columns are filled from the signed-in user.
        auth()->setUser($admin);

        DB::transaction(function () use ($admin): void {
            $types = $this->types();
            $this->teams($types);
            $this->areas($admin);

            if ($this->option('retire-others')) {
                $this->retireOthers();
            }
        });

        $result = $units->syncAllTeams();
        $this->components->info("İK birimlerinden ekiplere eklenen: {$result['added']}");

        foreach ($this->problems as $problem) {
            $this->components->warn($problem);
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, TicketType>
     */
    private function types(): array
    {
        $types = [];

        foreach (self::TYPES as $name => $definition) {
            $type = TicketType::query()->firstOrCreate(['name' => $name], [
                'description' => $definition['description'],
                'icon' => $definition['icon'],
                'color' => $definition['color'],
                'location_requirement' => $definition['location'],
                'resolve_location_requirement' => $definition['resolve_location'],
                'form_fields' => [],
                'cc_required' => false,
                'is_active' => true,
                'sort_order' => $definition['sort'],
            ]);

            $added = 0;

            foreach ($definition['topics'] as $order => $topic) {
                $added += $type->topics()->firstOrCreate(['name' => $topic], ['is_active' => true, 'sort_order' => ($order + 1) * 10])->wasRecentlyCreated ? 1 : 0;
            }

            $this->components->twoColumnDetail("Tip: {$name}", ($type->wasRecentlyCreated ? 'eklendi' : 'zaten var')." · {$added} yeni çözüm kategorisi");
            $types[$name] = $type;
        }

        return $types;
    }

    /**
     * @param  array<string, TicketType>  $types
     */
    private function teams(array $types): void
    {
        foreach (self::TEAMS as $name => $definition) {
            if (Team::query()->where('name', $name)->exists()) {
                $this->components->twoColumnDetail("Ekip: {$name}", 'zaten var');

                continue;
            }

            $supervisor = $this->person($definition['supervisor']);

            if ($supervisor === null) {
                $this->problems[] = "{$name} kurulmadı: amir {$definition['supervisor']} İK'da aktif olarak bulunamadı.";

                continue;
            }

            $team = Team::query()->create([
                'ticket_type_id' => $types[$definition['type']]->id,
                'name' => $name,
                'supervisor_employee_id' => $supervisor->id,
                'work_calendar_id' => WorkCalendar::standard()->id,
                'allow_self_assign' => true,
                'hold_alert_minutes' => 8 * 60,
                'include_sub_units' => true,
                'is_active' => true,
            ]);

            $team->slaPolicies()->createMany(TeamResource::defaultSlaRows());

            foreach ($definition['members'] ?? [] as $memberName) {
                $member = $this->person($memberName);

                if ($member === null) {
                    $this->problems[] = "{$name}: {$memberName} İK'da aktif olarak bulunamadı, eklenmedi.";
                } else {
                    $team->members()->attach($member->id, ['source' => Team::MEMBER_MANUAL]);
                }
            }

            $unitIds = OrgUnit::query()->whereIn('node_id', $definition['units'])->pluck('id')->all();
            $team->units()->sync($unitIds);

            if (count($unitIds) < count($definition['units'])) {
                $this->problems[] = "{$name}: İK birimi henüz okunmadı; üyeler birim gelince eklenir (hr:sync-units).";
            }

            $this->components->twoColumnDetail("Ekip: {$name}", "eklendi · amir {$supervisor->name}");
        }
    }

    /**
     * The one active HR record with this name; none when the name is missing
     * or shared. A missing company e-mail is HR's to fix: they still get the
     * bell and the phone.
     */
    private function person(string $name): ?Employee
    {
        $people = Employee::query()
            ->where('status', ActiveStatusEnum::ACTIVE)
            ->where('name', $name)
            ->onePerPerson()
            ->get();

        return $people->count() === 1 ? $people->first() : null;
    }

    private function areas(User $admin): void
    {
        foreach (self::AREAS as $companyName => $areas) {
            $company = Company::query()->where('name', $companyName)->first();

            if ($company === null) {
                $this->problems[] = "Lokasyonlar eklenmedi: {$companyName} şirketi İK'dan henüz gelmedi.";

                continue;
            }

            $added = 0;

            foreach ($areas as $areaName => $locations) {
                $area = Area::query()->firstOrCreate(
                    ['company_id' => $company->id, 'name' => $areaName],
                    ['status' => ActiveStatusEnum::ACTIVE, 'created_by' => $admin->id],
                );
                $added += $area->wasRecentlyCreated ? 1 : 0;

                foreach ($locations as $location) {
                    // Not SubArea::query(): it narrows to the signed-in user's rows.
                    $added += SubArea::firstOrCreate(['area_id' => $area->id, 'name' => $location], ['created_by' => $admin->id])->wasRecentlyCreated ? 1 : 0;
                }
            }

            $this->components->twoColumnDetail("Lokasyonlar: {$companyName}", "{$added} yeni kayıt");
        }
    }

    private function retireOthers(): void
    {
        $others = Team::query()->where('is_active', true)->whereNotIn('name', array_keys(self::TEAMS));
        $busy = (clone $others)->whereHas('tickets', fn ($query) => $query->whereIn('status', Ticket::unfinishedStatuses()))->pluck('name');
        $teams = $others->whereNotIn('name', $busy)->update(['is_active' => false]);

        foreach ($busy as $name) {
            $this->problems[] = "{$name} pasife alınmadı: bitmemiş talepleri var; önce aktarın ya da kapatın.";
        }

        $types = TicketType::query()->where('is_active', true)->whereNotIn('name', array_keys(self::TYPES))->update(['is_active' => false]);

        $this->components->twoColumnDetail('Pasife alınan', "{$teams} ekip · {$types} talep tipi");

        // Supervisors of switched-off teams lose the "Ekip Amiri" role.
        app(SupervisorRoleService::class)->syncAll();
    }
}
