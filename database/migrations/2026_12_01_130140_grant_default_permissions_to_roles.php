<?php

use App\Support\RolePermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Access is now decided by permissions only. Give every existing system role the permissions that
     * match what it could do by role name, on top of what was already ticked on the Roles page.
     *
     * The old RoleSeeder gave Approver, BOD and the worker roles "Update" on leave, overtime and
     * corrections, which did nothing while editing was limited to managers by role. Now it would let them
     * edit requests, so it is taken back; approving still goes through the approval actions.
     *
     * The Roles page offered "Assign:Bod" instead of "Assign:BOD". Under a case-insensitive collation the
     * two names collide, so the stray one and its grants are dropped before "Assign:BOD" is created.
     */
    public function up(): void
    {
        $this->dropStrayAssignBod();

        RolePermissions::ensurePermissionsExist();

        foreach (Role::query()->where('guard_name', 'web')->get() as $role) {
            RolePermissions::syncDefaults($role);
        }

        foreach (['Approver', 'BOD', 'Employee', 'Intern', 'Freelancer'] as $roleName) {
            $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();
            $role?->revokePermissionTo(array_values(array_filter(
                ['Update:LeaveRequest', 'Update:OvertimeRequest', 'Update:AttendanceCorrection'],
                fn (string $name): bool => $role->permissions->contains('name', $name),
            )));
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

    /**
     * A case-insensitive collation also returns "Assign:BOD" for this query, so the name is compared in
     * PHP. Only the panel's guard: a permission of the same name on another guard and its grants stay.
     */
    private function dropStrayAssignBod(): void
    {
        $tables = config('permission.table_names');
        $permissionKey = config('permission.column_names.permission_pivot_key') ?? 'permission_id';

        $strayIds = DB::table($tables['permissions'])->where('guard_name', 'web')->where('name', 'Assign:Bod')->get(['id', 'name'])
            ->filter(fn (object $permission): bool => $permission->name === 'Assign:Bod')
            ->pluck('id')
            ->all();

        if ($strayIds === []) {
            return;
        }

        DB::table($tables['role_has_permissions'])->whereIn($permissionKey, $strayIds)->delete();
        DB::table($tables['model_has_permissions'])->whereIn($permissionKey, $strayIds)->delete();
        DB::table($tables['permissions'])->whereIn('id', $strayIds)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
