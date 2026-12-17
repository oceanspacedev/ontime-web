<?php

use App\Enums\SystemRole;
use App\Support\RolePermissions;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Creates "Impersonate:User" ("Masuk sebagai akun lain"). It is no role's default, so only the
     * Superadmin role, which holds every permission, gets it; the Roles page can tick it for others.
     */
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        RolePermissions::ensurePermissionsExist();

        $superadmin = Role::query()->where('guard_name', 'web')->where('name', SystemRole::Superadmin->value)->first();

        if ($superadmin !== null) {
            RolePermissions::syncDefaults($superadmin, keepExisting: true);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * The permission stays: removing it would take access away from accounts that use it.
     */
    public function down(): void
    {
        //
    }
};
