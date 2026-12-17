<?php

namespace App\Filament\Pages;

use App\Enums\ActiveStatusEnum;
use App\Filament\Resources\EmployeeResource;
use App\Models\Employee;
use App\Services\OrgUnitService;
use Filament\Pages\Page;
use Livewire\Attributes\Computed;

/**
 * Kullanıcı Yönetimi › Organizasyon Şeması: HR's units as a chart, who
 * works where, and for a person their first- and second-degree managers
 * (the approvers of requests that need one).
 */
class OrganizationChart extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?int $navigationSort = 25;

    protected static string $view = 'filament.pages.organization-chart';

    public ?string $selectedNode = null;

    public ?int $selectedPerson = null;

    public string $personSearch = '';

    /**
     * Units nobody works in (HR keeps many) stay hidden unless asked for.
     */
    public bool $showEmpty = false;

    public static function getNavigationGroup(): ?string
    {
        return __('ui.user_management');
    }

    public static function getNavigationLabel(): string
    {
        return __('ui.org_chart');
    }

    public function getTitle(): string
    {
        return __('ui.org_chart');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return (bool) ($user?->hasRole('super_admin') || $user?->can('page_OrganizationChart'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Computed(persist: true, seconds: 300)]
    public function fullChart(): array
    {
        return app(OrgUnitService::class)->chart();
    }

    /**
     * The chart as shown: without empty units unless asked, the biggest
     * top units first.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function chart(): array
    {
        $prune = function (array $units) use (&$prune): array {
            return collect($units)
                ->filter(fn (array $unit): bool => $this->showEmpty || $unit['total'] > 0)
                ->map(fn (array $unit): array => ['children' => $prune($unit['children'])] + $unit)
                ->values()
                ->all();
        };

        return collect($prune($this->fullChart))->sortBy([['total', 'desc'], ['name', 'asc']])->values()->all();
    }

    #[Computed]
    public function emptyUnits(): int
    {
        $count = function (array $units) use (&$count): int {
            return collect($units)->sum(fn (array $unit): int => ($unit['total'] === 0 ? 1 : 0) + $count($unit['children']));
        };

        return $count($this->fullChart);
    }

    public function selectUnit(string $node): void
    {
        $this->selectedNode = $node;
        $this->selectedPerson = null;
    }

    public function selectPerson(int $employeeId): void
    {
        $this->selectedPerson = $employeeId;
        $this->selectedNode = null;
    }

    public function closePanel(): void
    {
        $this->selectedNode = null;
        $this->selectedPerson = null;
    }

    /**
     * @return array{name: string, people: array<int, array{id: int, name: string, manager: bool, url: string}>}|null
     */
    #[Computed]
    public function unit(): ?array
    {
        if ($this->selectedNode === null) {
            return null;
        }

        $service = app(OrgUnitService::class);
        $unit = $service->units()->get($this->selectedNode);

        return $unit === null ? null : [
            'name' => $unit->path($service->units()),
            'people' => $service->unitPeople($this->selectedNode)
                ->map(fn (array $person): array => $person + ['url' => EmployeeResource::getUrl('view', ['record' => $person['id']])])
                ->all(),
        ];
    }

    /**
     * @return array<int, array{id: int, name: string, company: ?string}>
     */
    #[Computed]
    public function personResults(): array
    {
        $search = trim($this->personSearch);

        if (mb_strlen($search) < 2) {
            return [];
        }

        return Employee::query()
            ->with('company')
            ->where('status', ActiveStatusEnum::ACTIVE)
            ->where('name', 'like', "%{$search}%")
            ->onePerPerson()
            ->orderBy('name')
            ->limit(12)
            ->get()
            ->map(fn (Employee $employee): array => ['id' => (int) $employee->id, 'name' => $employee->name, 'company' => $employee->company?->name ?? $employee->company_name])
            ->all();
    }

    /**
     * @return array{name: string, url: string, units: array<int, string>, chain: array<int, array<int, array{name: string, url: string}>>}|null
     */
    #[Computed]
    public function person(): ?array
    {
        $employee = $this->selectedPerson ? Employee::query()->with('company')->find($this->selectedPerson) : null;

        if ($employee === null) {
            return null;
        }

        $service = app(OrgUnitService::class);

        return [
            'name' => $employee->name,
            'url' => EmployeeResource::getUrl('view', ['record' => $employee]),
            'units' => $service->unitsOf($employee),
            'chain' => collect($service->managerChain($employee))
                ->map(fn ($managers): array => $managers->map(fn (Employee $manager): array => [
                    'name' => $manager->name,
                    'url' => EmployeeResource::getUrl('view', ['record' => $manager]),
                ])->all())
                ->all(),
        ];
    }
}
