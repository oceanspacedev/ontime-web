<?php

namespace Tests\Feature;

use App\Enums\SystemRole;
use App\Models\User;
use App\Policies\RolePolicy;
use App\Support\RolePermissions;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\CreateRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\ListRoles;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use BezhanSalleh\FilamentShield\Support\Utils;
use Database\Seeders\RoleSeeder;
use Filament\Actions\DeleteAction;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Shield rules shared with gais-web and helpdesk-web: the Superadmin role holds every permission
 * (permissions:sync-super-role), only the Superadmin manages roles, and system roles keep their name.
 */
class ShieldRoleRulesTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_06_140000_sync_super_role_permissions.php';

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_super_admin_role_name_comes_from_the_shield_config_and_the_enum(): void
    {
        $this->assertSame(SystemRole::Superadmin->value, config('filament-shield.super_admin.name'));
        $this->assertSame('Superadmin', User::superAdminRoleName());
        $this->assertSame(User::superAdminRoleName(), Utils::getSuperAdminName());

        config(['filament-shield.super_admin.name' => 'Pemilik']);
        $this->assertSame('Pemilik', User::superAdminRoleName());
    }

    public function test_sync_command_gives_superadmin_every_permission_and_touches_nothing_else(): void
    {
        // The migrations make some roles and tests/TestCase gives a new role its defaults; the state
        // below is what the Roles page or an older deploy can leave behind.
        $superadmin = Role::create(['name' => 'Superadmin']);
        RolePermissions::syncDefaults(Role::findOrCreate('Admin', 'web'), keepExisting: false);
        $custom = Role::create(['name' => 'Auditor']);
        $roles = Role::query()->orderBy('name')->pluck('name')->all();

        // A name the application no longer knows, a permission of another guard, and names that are missing.
        $stale = Permission::create(['name' => 'view_any_activity', 'guard_name' => 'web']);
        Permission::create(['name' => 'ViewAny:Shift', 'guard_name' => 'api']);
        $custom->givePermissionTo($stale);
        Permission::query()->where('guard_name', 'web')->where('name', 'like', '%:Shift')->get()->each->delete();
        $superadmin->revokePermissionTo(['Update:User', 'Impersonate:User']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $known = count(RolePermissions::all());
        $adminBefore = $this->permissionNames('Admin');
        $this->assertNotContains('Update:Shift', $adminBefore);
        $this->assertCount($known - 6 - 2, $this->permissionNames('Superadmin'));
        $policies = $this->policyFiles();

        // Six "…:Shift" names created; those, the two unticked ones and the stale name attached.
        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('6 permission dibuat, 9 permission dipasang ke role Superadmin.')
            ->assertSuccessful();

        $webPermissions = Permission::query()->where('guard_name', 'web')->pluck('name')->sort()->values()->all();
        $this->assertSame(collect([...RolePermissions::all(), 'view_any_activity'])->sort()->values()->all(), $webPermissions);
        $this->assertSame($webPermissions, $this->permissionNames('Superadmin'));
        $this->assertSame($adminBefore, $this->permissionNames('Admin'));
        $this->assertSame(['view_any_activity'], $this->permissionNames('Auditor'));
        $this->assertSame(1, Permission::query()->where('guard_name', 'api')->count());

        // Running it again changes nothing.
        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('0 permission dibuat, 0 permission dipasang ke role Superadmin.')
            ->assertSuccessful();
        $this->assertSame($webPermissions, $this->permissionNames('Superadmin'));

        // A permission unticked for the Superadmin on the Roles page comes back.
        Role::findByName('Superadmin')->revokePermissionTo(['View:Horizon', 'Delete:User']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('0 permission dibuat, 2 permission dipasang ke role Superadmin.')
            ->assertSuccessful();

        $this->assertSame($webPermissions, $this->permissionNames('Superadmin'));
        $this->assertSame($adminBefore, $this->permissionNames('Admin'));
        $this->assertSame(['view_any_activity'], $this->permissionNames('Auditor'));
        $this->assertSame($roles, Role::query()->orderBy('name')->pluck('name')->all());
        $this->assertSame($policies, $this->policyFiles(), 'The sync command must not write policies.');
    }

    public function test_sync_command_fails_without_the_superadmin_role_and_changes_nothing(): void
    {
        Role::create(['name' => 'Auditor']);
        Permission::query()->where('name', 'like', '%:Shift')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertDatabaseMissing('roles', ['name' => 'Superadmin']);
        $permissions = Permission::query()->count();
        $granted = DB::table('role_has_permissions')->count();
        $roles = Role::query()->count();

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('Role Superadmin tidak ditemukan.')
            ->assertFailed();

        $this->assertSame($permissions, Permission::query()->count());
        $this->assertSame($granted, DB::table('role_has_permissions')->count());
        $this->assertSame($roles, Role::query()->count());
    }

    public function test_sync_migration_runs_the_command_and_skips_a_database_without_the_role(): void
    {
        $migration = require database_path(self::MIGRATION);
        Permission::query()->where('name', 'like', '%:Shift')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertDatabaseMissing('roles', ['name' => 'Superadmin']);
        $permissions = Permission::query()->count();
        $granted = DB::table('role_has_permissions')->count();

        $migration->up();
        $this->assertSame($permissions, Permission::query()->count());
        $this->assertSame($granted, DB::table('role_has_permissions')->count());
        $this->assertDatabaseMissing('roles', ['name' => 'Superadmin']);

        $this->seed(RoleSeeder::class);
        Role::findByName('Superadmin')->syncPermissions([]);
        Permission::query()->where('name', 'like', '%:Shift')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $others = collect(SystemRole::names())
            ->reject(fn (string $name): bool => $name === 'Superadmin')
            ->mapWithKeys(fn (string $name): array => [$name => $this->permissionNames($name)])
            ->all();

        $migration->up();
        $migration->up();

        $webPermissions = Permission::query()->where('guard_name', 'web')->pluck('name')->sort()->values()->all();
        $this->assertContains('Update:Shift', $webPermissions);
        $this->assertSame([], array_values(array_diff(RolePermissions::all(), $webPermissions)));
        $this->assertSame($webPermissions, $this->permissionNames('Superadmin'));

        foreach ($others as $name => $permissions) {
            $this->assertSame($permissions, $this->permissionNames($name), $name);
        }
    }

    public function test_sync_migration_fails_loudly_when_the_command_fails(): void
    {
        // A Superadmin role of another guard: the role exists, but the command finds none for the panel.
        Role::create(['name' => 'Superadmin', 'guard_name' => 'api']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('permissions:sync-super-role gagal');

        (require database_path(self::MIGRATION))->up();
    }

    public function test_role_seeder_gives_superadmin_every_permission_and_stops_when_shield_generate_fails(): void
    {
        $this->seed(RoleSeeder::class);

        $this->assertSame(
            Permission::query()->where('guard_name', 'web')->pluck('name')->sort()->values()->all(),
            $this->permissionNames('Superadmin'),
        );
        $this->assertSame(0, Artisan::call('permissions:sync-super-role'));
        $this->assertStringContainsString('0 permission dibuat, 0 permission dipasang', Artisan::output());

        app(Kernel::class)->registerCommand(new class extends Command
        {
            protected $signature = 'shield:generate {--all} {--option=} {--panel=}';

            public function handle(): int
            {
                $this->error('tidak bisa membuat permission');

                return self::FAILURE;
            }
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('shield:generate gagal');

        $this->seed(RoleSeeder::class);
    }

    public function test_only_superadmin_views_creates_updates_and_deletes_roles(): void
    {
        $this->seed(RoleSeeder::class);
        $custom = Role::create(['name' => 'Auditor']);
        // Every Role box ticked: still not enough to open or change roles.
        Role::findByName('Admin')->givePermissionTo(Permission::query()->where('name', 'like', '%:Role')->get());
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin);

        $this->assertTrue($admin->hasPermissionTo('Update:Role'));
        $this->assertFalse($admin->can('viewAny', Role::class));
        $this->assertFalse($admin->can('create', Role::class));

        foreach (['view', 'update', 'delete'] as $ability) {
            $this->assertFalse($admin->can($ability, $custom), $ability);
            $this->assertFalse($admin->can($ability, Role::findByName('Admin')), $ability.' own role');
        }

        $this->assertFalse(RoleResource::canAccess());
        Livewire::test(ListRoles::class)->assertForbidden();
        Livewire::test(CreateRole::class)->assertForbidden();
        Livewire::test(EditRole::class, ['record' => $custom->getKey()])->assertForbidden();
        Livewire::test(EditRole::class, ['record' => Role::findByName('Admin')->getKey()])->assertForbidden();

        $superadmin = User::factory()->create();
        $superadmin->assignRole('Superadmin');
        $this->actingAs($superadmin);

        $this->assertTrue($superadmin->can('viewAny', Role::class));
        $this->assertTrue($superadmin->can('create', Role::class));
        $this->assertTrue($superadmin->can('update', $custom));
        $this->assertTrue($superadmin->can('delete', $custom));

        Livewire::test(ListRoles::class)->assertOk();
        Livewire::test(CreateRole::class)->assertOk();
        Livewire::test(EditRole::class, ['record' => $custom->getKey()])
            ->fillForm(['name' => 'Auditor Internal'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('Auditor Internal', $custom->fresh()->name);

        Livewire::test(EditRole::class, ['record' => $custom->getKey()])
            ->callAction(DeleteAction::class);
        $this->assertNull(Role::query()->find($custom->getKey()));
    }

    public function test_role_policy_is_the_one_registered_for_the_shield_role_resource(): void
    {
        $this->assertSame(Role::class, RoleResource::getModel());
        $this->assertInstanceOf(RolePolicy::class, Gate::getPolicyFor(Role::class));
        $this->assertTrue(config('filament-shield.register_role_policy'));
    }

    public function test_roles_menu_sits_in_the_system_settings_group_in_both_languages(): void
    {
        $this->assertSame('Pengaturan Sistem', RoleResource::getNavigationGroup());

        app()->setLocale('en');
        $this->assertSame('Pengaturan Sistem', RoleResource::getNavigationGroup());
    }

    public function test_every_system_role_keeps_its_name_and_cannot_be_deleted(): void
    {
        $this->seed(RoleSeeder::class);
        $superadmin = User::factory()->create();
        $superadmin->assignRole('Superadmin');
        $this->actingAs($superadmin);

        foreach (SystemRole::names() as $name) {
            $role = Role::findByName($name);
            $permissions = $this->permissionNames($name);

            $this->assertFalse($role->delete(), $name);

            try {
                $role->update(['name' => $name.' Baru']);
                $this->fail($name.' must not be renamed.');
            } catch (ValidationException $exception) {
                $this->assertSame(
                    ['data.name' => ['Nama role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi.']],
                    $exception->errors(),
                );
            }

            try {
                // A fresh instance: the refused rename above left its name dirty.
                Role::findByName($name)->update(['guard_name' => 'api']);
                $this->fail($name.' must stay on its guard.');
            } catch (ValidationException $exception) {
                $this->assertSame(
                    ['data.guard_name' => ['Guard role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi.']],
                    $exception->errors(),
                );
            }

            $this->assertSame('web', Role::query()->whereKey($role->getKey())->value('guard_name'), $name);

            Livewire::test(EditRole::class, ['record' => $role->getKey()])
                ->callAction(DeleteAction::class)
                ->assertNotified('Data tidak dapat dihapus');

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->assertSame($name, Role::query()->findOrFail($role->getKey())->name);
            $this->assertSame($permissions, $this->permissionNames($name), $name);
        }
    }

    /**
     * @return list<string>
     */
    private function permissionNames(string $role): array
    {
        return Role::findByName($role)->permissions()->pluck('name')->sort()->values()->all();
    }

    /**
     * @return array<string, string>
     */
    private function policyFiles(): array
    {
        return collect(File::allFiles(app_path('Policies')))
            ->mapWithKeys(fn ($file): array => [$file->getRelativePathname() => hash_file('sha256', $file->getPathname())])
            ->sortKeys()
            ->all();
    }
}
