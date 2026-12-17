<?php

use App\Enums\SystemRole;
use App\Support\RolePermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * The Roles page offered "Assign:Bod" and "*:Company" instead of "Assign:BOD" and "*:ApprovalFlow",
     * so saving a role there removed those defaults. Give every system role its defaults back, on top
     * of what was ticked on the Roles page, and drop the stray "Assign:Bod".
     *
     * This also creates the permissions added since the last grant ("View:Horizon", "View:LogViewer",
     * "Download:LogViewer", "Delete:LogViewer", "ViewAny:Holiday", "ViewAny:CompanyPolicy"). They are
     * no role's default, so only the Superadmin, who holds every permission, gets them.
     */
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $tables = config('permission.table_names');
        $permissionKey = config('permission.column_names.permission_pivot_key') ?? 'permission_id';

        // A case-insensitive collation also returns "Assign:BOD" here, so the name is compared in PHP.
        // Only the panel's guard: a permission of the same name on another guard and its grants stay.
        $strayIds = DB::table($tables['permissions'])->where('guard_name', 'web')->where('name', 'Assign:Bod')->get(['id', 'name'])
            ->filter(fn (object $permission): bool => $permission->name === 'Assign:Bod')
            ->pluck('id')
            ->all();

        if ($strayIds !== []) {
            DB::table($tables['role_has_permissions'])->whereIn($permissionKey, $strayIds)->delete();
            DB::table($tables['model_has_permissions'])->whereIn($permissionKey, $strayIds)->delete();
            DB::table($tables['permissions'])->whereIn('id', $strayIds)->delete();
        }

        RolePermissions::ensurePermissionsExist();

        foreach (Role::query()->where('guard_name', 'web')->whereIn('name', SystemRole::names())->get() as $role) {
            RolePermissions::syncDefaults($role, keepExisting: true);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * The granted permissions stay: removing them would take access away from accounts that use it.
     */
    public function down(): void
    {
        //
    }
};
