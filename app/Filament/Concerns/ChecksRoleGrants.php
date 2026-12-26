<?php

namespace App\Filament\Concerns;

use App\Filament\Resources\RoleResource;
use App\Services\RoleGrants;
use Filament\Notifications\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Creating and editing a role: nobody puts a right into a role that they do
 * not hold, and nobody makes a second super_admin (checked on the server,
 * whatever the form sent).
 */
trait ChecksRoleGrants
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function checkedRoleData(array $data): array
    {
        $data['guard_name'] = 'web';
        $this->data['guard_name'] = 'web';

        $role = $this->record instanceof Role ? $this->record : null;
        $reserved = RoleGrants::superAdminRole();
        $isReserved = Str::lower(trim((string) ($data['name'] ?? ''))) === $reserved;

        // Only the super_admin role itself carries that name, and it keeps it.
        if ($isReserved !== ($role?->name === $reserved)) {
            $this->refuseRole(__('ui.role_name_reserved'));
        }

        $added = $this->permissions->diff($role?->permissions->pluck('name') ?? []);
        $beyond = app(RoleGrants::class)->beyond(auth()->user(), $added);

        if ($beyond->isNotEmpty()) {
            $this->refuseRole(__('ui.role_beyond_own', [
                'names' => $beyond->map(fn (string $permission): string => RoleResource::permissionLabel($permission))->implode(', '),
            ]));
        }

        return $data;
    }

    private function refuseRole(string $message): void
    {
        Notification::make()->danger()->title($message)->persistent()->send();

        $this->halt(true);
    }
}
