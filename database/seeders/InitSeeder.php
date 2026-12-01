<?php

namespace Database\Seeders;

use App\Enums\UserStatusEnum;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Spatie\Permission\Models\Role;

/**
 * First-install essentials: Shield permissions of every resource, page and
 * widget, and the break-glass system administrator (config app.admin) with
 * the super_admin role. Safe to run again.
 */
class InitSeeder extends Seeder
{
    public function run(): void
    {
        // Permission rows only: policies are hand-written (a generated
        // TicketPolicy would lock team requests behind the wrong permissions).
        Artisan::call('shield:generate', [
            '--all' => true,
            '--option' => 'permissions',
            '--panel' => 'dashboard',
            '--no-interaction' => true,
        ]);

        $username = (string) config('app.admin.username');
        $password = (string) config('app.admin.password');

        if ($username === '' || $password === '') {
            throw new RuntimeException('APP_ADMIN_USERNAME / APP_ADMIN_PASSWORD tanımlı değil.');
        }

        $admin = User::withoutGlobalScopes()->firstOrNew(['username' => $username]);

        $admin->fill([
            'name' => $admin->name ?: 'Sistem Yöneticisi',
            'email' => $admin->email ?: config('app.admin.email'),
            'status' => UserStatusEnum::ACTIVE,
        ]);

        if (! $admin->exists || ! Hash::check($password, (string) $admin->password)) {
            $admin->password = Hash::make($password);
        }

        $admin->deleted_at = null;
        $admin->save();

        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
    }
}
