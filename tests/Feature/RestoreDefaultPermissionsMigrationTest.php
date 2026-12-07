<?php

namespace Tests\Feature;

use App\Enums\SystemRole;
use App\Models\User;
use App\Support\RolePermissions;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The migration that repairs what the Roles page removed while it offered the wrong permission names,
 * and hands the Superadmin the permissions added since the last grant.
 */
class RestoreDefaultPermissionsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_06_120000_restore_default_permissions_of_system_roles.php';

    private const NEW_PERMISSIONS = [
        'View:Horizon', 'View:LogViewer', 'Download:LogViewer', 'Delete:LogViewer',
        'ViewAny:Holiday', 'ViewAny:CompanyPolicy',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RoleSeeder::class);
    }

    public function test_it_restores_the_defaults_the_roles_page_removed(): void
    {
        $lost = ['Assign:BOD', ...array_map(fn (string $action): string => "{$action}:ApprovalFlow", ['ViewAny', 'View', 'Create', 'Update', 'Delete', 'DeleteAny'])];
        $admin = Role::findByName(SystemRole::Admin->value);
        $coordinator = Role::findByName(SystemRole::Koordinator->value);

        $admin->revokePermissionTo($lost);
        $coordinator->revokePermissionTo('Assign:BOD');

        $this->runMigration();

        $this->assertSame([], array_values(array_diff($lost, $admin->permissions()->pluck('name')->all())));
        $this->assertContains('Assign:BOD', $coordinator->permissions()->pluck('name')->all());

        foreach (RolePermissions::defaults() as $roleName => $defaults) {
            $this->assertSame([], array_values(array_diff($defaults, Role::findByName($roleName)->permissions()->pluck('name')->all())), $roleName);
        }
    }

    public function test_it_keeps_what_was_ticked_on_the_roles_page_and_leaves_other_roles_alone(): void
    {
        $employee = Role::findByName(SystemRole::Employee->value);
        $employee->givePermissionTo('ViewAny:Shift');

        $custom = Role::create(['name' => 'Pengawas']);
        $custom->givePermissionTo('ViewAny:Attendance');

        $this->runMigration();

        $this->assertContains('ViewAny:Shift', $employee->permissions()->pluck('name')->all());
        $this->assertSame(['ViewAny:Attendance'], $custom->permissions()->pluck('name')->all());
    }

    public function test_it_removes_the_stray_assign_bod_permission_and_its_grants_only(): void
    {
        $stray = Permission::create(['name' => 'Assign:Bod', 'guard_name' => 'web']);
        $admin = Role::findByName(SystemRole::Admin->value);
        $admin->givePermissionTo($stray);
        $holder = User::factory()->create();
        $holder->givePermissionTo($stray);

        $this->runMigration();

        $names = Permission::query()->pluck('name')->all();

        $this->assertNotContains('Assign:Bod', $names);
        $this->assertContains('Assign:BOD', $names);
        $this->assertSame(0, DB::table('role_has_permissions')->where('permission_id', $stray->id)->count());
        $this->assertSame(0, DB::table('model_has_permissions')->where('permission_id', $stray->id)->count());
        $this->assertContains('Assign:BOD', $admin->permissions()->pluck('name')->all());
    }

    public function test_assign_bod_of_another_guard_and_its_grants_stay(): void
    {
        $stray = Permission::create(['name' => 'Assign:Bod', 'guard_name' => 'web']);
        Role::findByName(SystemRole::Admin->value)->givePermissionTo($stray);

        $apiPermission = Permission::create(['name' => 'Assign:Bod', 'guard_name' => 'api']);
        $apiRole = Role::create(['name' => 'Integrasi', 'guard_name' => 'api']);
        $apiRole->givePermissionTo($apiPermission);
        DB::table('model_has_permissions')->insert([
            'permission_id' => $apiPermission->id,
            'model_type' => (new User)->getMorphClass(),
            'model_id' => User::factory()->create()->id,
        ]);

        $this->runMigration();

        $this->assertSame(['api'], Permission::query()->get()->filter(fn (Permission $permission): bool => $permission->name === 'Assign:Bod')->pluck('guard_name')->all());
        $this->assertSame(1, DB::table('role_has_permissions')->where('permission_id', $apiPermission->id)->count());
        $this->assertSame(1, DB::table('model_has_permissions')->where('permission_id', $apiPermission->id)->count());
        $this->assertSame(0, DB::table('role_has_permissions')->where('permission_id', $stray->id)->count());
        $this->assertSame(['Assign:Bod'], $apiRole->permissions()->pluck('name')->all());
    }

    public function test_new_permissions_go_to_the_superadmin_only(): void
    {
        // As on a database that was migrated before these permissions existed.
        $ids = Permission::query()->whereIn('name', self::NEW_PERMISSIONS)->pluck('id')->all();
        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        Permission::query()->whereIn('id', $ids)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->runMigration();

        $this->assertSame([], array_values(array_diff(self::NEW_PERMISSIONS, Role::findByName(SystemRole::Superadmin->value)->permissions()->pluck('name')->all())));
        $this->assertSame(Permission::query()->count(), Role::findByName(SystemRole::Superadmin->value)->permissions()->count());

        foreach (SystemRole::cases() as $systemRole) {
            if ($systemRole === SystemRole::Superadmin) {
                continue;
            }

            $this->assertSame([], array_values(array_intersect(self::NEW_PERMISSIONS, Role::findByName($systemRole->value)->permissions()->pluck('name')->all())), $systemRole->value);
        }
    }

    public function test_it_runs_on_a_database_without_roles(): void
    {
        DB::table('role_has_permissions')->delete();
        DB::table('roles')->delete();

        $this->runMigration();

        $this->assertSame(0, Role::query()->count());
        $this->assertSame([], array_values(array_diff(self::NEW_PERMISSIONS, Permission::query()->pluck('name')->all())));
    }

    private function runMigration(): void
    {
        (require database_path(self::MIGRATION))->up();
    }
}
