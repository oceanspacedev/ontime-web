<?php

use App\Support\RolePermissions;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Access is now decided by permissions only. Give every existing system role the permissions that
     * match what it could do by role name, on top of what was already ticked on the Roles page.
     *
     * The old RoleSeeder gave Approver and BOD "Update" on leave, overtime and corrections, which did
     * nothing while editing was limited to managers by role. Now it would let them edit requests, so it
     * is taken back; approving still goes through the approval actions.
     */
    public function up(): void
    {
        RolePermissions::ensurePermissionsExist();

        foreach (Role::query()->where('guard_name', 'web')->get() as $role) {
            RolePermissions::syncDefaults($role);
        }

        foreach (['Approver', 'BOD'] as $roleName) {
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
};
