<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\RolePermissions;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The Superadmin role holds every permission, so the Roles page shows what the role can really do and
 * checks that do not go through Gate::before (the role's own permission list, Core SSO, the mobile app)
 * agree with it. Creates the permissions the application knows (RolePermissions::all()) and gives the
 * role every permission of its guard. Safe to run again; no other role is touched, nothing is detached
 * and no policy is generated.
 */
class SyncSuperRolePermissions extends Command
{
    protected $signature = 'permissions:sync-super-role';

    protected $description = 'Buat permission yang dikenal aplikasi dan pastikan role Superadmin memegang semuanya';

    public function handle(): int
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $name = User::superAdminRoleName();
        $guard = Filament::getPanel('admin')->getAuthGuard();
        $role = Role::query()->where('name', $name)->where('guard_name', $guard)->first();

        if ($role === null) {
            $this->error("Role {$name} tidak ditemukan. Tidak ada yang diubah.");

            return self::FAILURE;
        }

        $created = RolePermissions::ensurePermissionsExist($guard);

        $unattached = Permission::query()
            ->where('guard_name', $guard)
            ->whereNotIn('id', $role->permissions()->pluck('id'))
            ->pluck('id')
            ->all();

        if ($unattached !== []) {
            $role->permissions()->syncWithoutDetaching($unattached);
        }

        $registrar->forgetCachedPermissions();

        $this->info(sprintf('%d permission dibuat, %d permission dipasang ke role %s.', $created, count($unattached), $name));

        return self::SUCCESS;
    }
}
