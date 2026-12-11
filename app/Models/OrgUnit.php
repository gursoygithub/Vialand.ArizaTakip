<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * A unit of HR's organization tree (GYS.HR). Read only here: OrgUnitService
 * keeps it in step with the feed.
 */
class OrgUnit extends Model
{
    protected $fillable = ['node_id', 'parent_node_id', 'name', 'is_active', 'hr_event_at'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * "ÜST BİRİM › BİRİM": many units share a name, so two levels above are
     * shown.
     *
     * @param  Collection<string, OrgUnit>  $units  all units keyed by node id
     */
    public function path(Collection $units): string
    {
        $names = [$this->name];
        $parent = $this->parent_node_id;

        while (count($names) < 3 && $parent !== null && ($unit = $units->get($parent)) !== null) {
            array_unshift($names, $unit->name);
            $parent = $unit->parent_node_id;
        }

        return implode(' › ', $names);
    }
}
