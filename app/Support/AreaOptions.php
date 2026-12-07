<?php

namespace App\Support;

use App\Enums\ActiveStatusEnum;
use App\Models\Area;
use Illuminate\Database\Eloquent\Collection;

/**
 * Bölge choices grouped by company. Every company has its own areas and
 * names repeat ("Depo", "Ofis"), so pickers show them under the company;
 * the given company (usually the requester's) comes first. Shared by the
 * panel and the mobile API.
 */
class AreaOptions
{
    /**
     * Active areas, the preferred company's first, then by company and name.
     *
     * @return Collection<int, Area>
     */
    public static function areas(?int $preferredCompanyId = null): Collection
    {
        return Area::query()
            ->where('status', ActiveStatusEnum::ACTIVE)
            ->with(['company:id,name'])
            ->get()
            ->sortBy([
                fn (Area $a, Area $b): int => ((int) ($b->company_id === $preferredCompanyId && $preferredCompanyId !== null)) <=> ((int) ($a->company_id === $preferredCompanyId && $preferredCompanyId !== null)),
                fn (Area $a, Area $b): int => strcmp((string) $a->company?->name, (string) $b->company?->name),
                fn (Area $a, Area $b): int => strcmp((string) $a->name, (string) $b->name),
            ])
            ->values();
    }

    /**
     * For a select: company name => [area id => area name].
     *
     * @param  array<int, int>  $keepIds  areas to list even when inactive (already chosen)
     * @return array<string, array<int, string>>
     */
    public static function grouped(?int $preferredCompanyId = null, array $keepIds = []): array
    {
        $areas = self::areas($preferredCompanyId);

        if ($keepIds !== []) {
            $areas = $areas->merge(Area::query()->with('company:id,name')->whereKey($keepIds)->whereNotIn('id', $areas->modelKeys())->get());
        }

        $groups = [];

        foreach ($areas as $area) {
            $groups[$area->company?->name ?? __('ui.area_without_company')][$area->id] = $area->name;
        }

        return $groups;
    }
}
