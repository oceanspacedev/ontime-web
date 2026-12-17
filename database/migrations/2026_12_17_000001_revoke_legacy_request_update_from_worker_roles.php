<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Follow-up for environments that already ran `2026_12_01_130140_grant_default_permissions_to_roles`
     * before it took `Update:LeaveRequest`, `Update:OvertimeRequest`, and `Update:AttendanceCorrection`
     * back from worker roles (`Employee`, `Intern`, `Freelancer`). Safe to run when none are held.
     */
    public function up(): void
    {
        $tables = config('permission.table_names');

        if (! Schema::hasTable($tables['roles'])
            || ! Schema::hasTable($tables['permissions'])
            || ! Schema::hasTable($tables['role_has_permissions'])) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['Employee', 'Intern', 'Freelancer'] as $roleName) {
            $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();

            if (! $role) {
                continue;
            }

            $held = array_values(array_filter(
                ['Update:LeaveRequest', 'Update:OvertimeRequest', 'Update:AttendanceCorrection'],
                fn (string $name): bool => $role->permissions->contains('name', $name),
            ));

            if ($held !== []) {
                $role->revokePermissionTo($held);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Legacy request-edit grants for worker roles are intentionally not restored.
     */
    public function down(): void
    {
        //
    }
};
