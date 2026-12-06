<?php

namespace Tests\Feature;

use App\Enums\SystemRole;
use App\Models\User;
use App\Support\PermissionCatalog;
use App\Support\RolePermissions;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * permissions:prune-stale (lists leftover permission rows, deletes them only with --force) and
 * foundation:audit (the read-only data check before a release).
 */
class PermissionMaintenanceCommandsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * What older releases left behind: actions and resources the Roles page no longer offers, the
     * wrongly cased "Assign:Bod", and names from before the "Action:Model" format.
     */
    private const STALE = [
        'Assign:Bod', 'DeleteAny:Role', 'DeleteAny:Tenant', 'ForceDelete:Company', 'Reorder:Shift', 'Restore:Employee',
        'Update:Approver', 'ViewAny:Tenant', 'view_any_activity',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RoleSeeder::class);
    }

    public function test_the_known_catalog_is_what_the_roles_page_offers_and_the_code_grants(): void
    {
        $this->assertSame('web', PermissionCatalog::guard());
        $this->assertEqualsCanonicalizing(RolePermissions::all(), PermissionCatalog::known());
        $this->assertSame([], PermissionCatalog::stale()->all());

        foreach (self::STALE as $name) {
            $this->assertNotContains($name, PermissionCatalog::known());
        }

        $this->artisan('permissions:prune-stale')->expectsOutputToContain('Tidak ada permission usang.')->assertSuccessful();
        $this->artisan('permissions:prune-stale', ['--force' => true])->expectsOutputToContain('Tidak ada permission usang.')->assertSuccessful();
    }

    public function test_a_cached_config_of_an_older_release_does_not_decide_the_catalog(): void
    {
        // What Laravel answers once it booted from bootstrap/cache/config.php.
        $this->app->instance('config_loaded_from_cache', true);
        $this->assertTrue(app()->configurationIsCached());

        // What the previous release cached: every resource still offered "Restore", Klien included.
        config([
            'filament-shield.policies.merge' => true,
            'filament-shield.policies.methods' => ['viewAny', 'restore'],
            'filament-shield.resources.exclude' => [],
        ]);
        Permission::create(['name' => 'Restore:Employee', 'guard_name' => 'web']);

        $this->assertNotContains('Restore:Employee', PermissionCatalog::known());
        $this->assertEqualsCanonicalizing(RolePermissions::all(), PermissionCatalog::known());
        $this->assertSame(['Restore:Employee'], PermissionCatalog::stale()->pluck('name')->all());

        $this->artisan('permissions:prune-stale')
            ->expectsOutputToContain('1 permission usang ditemukan. Jalankan dengan --force untuk menghapusnya.')
            ->assertSuccessful();
    }

    public function test_prune_lists_stale_rows_with_their_holders_and_deletes_nothing_by_default(): void
    {
        [$auditor, $user] = $this->leaveStaleRowsBehind();
        $counts = $this->rowCounts();

        $this->artisan('permissions:prune-stale')
            ->expectsTable(['Permission', 'Role', 'User (langsung)'], [
                ['Assign:Bod', 2, 0],
                ['DeleteAny:Role', 1, 0],
                ['DeleteAny:Tenant', 1, 0],
                ['ForceDelete:Company', 1, 0],
                ['Reorder:Shift', 1, 0],
                ['Restore:Employee', 2, 1],
                ['Update:Approver', 1, 0],
                ['ViewAny:Tenant', 1, 0],
                ['view_any_activity', 1, 0],
            ])
            ->expectsOutputToContain('9 permission usang ditemukan. Jalankan dengan --force untuk menghapusnya.')
            ->assertExitCode(0);

        $this->assertSame($counts, $this->rowCounts());
        $this->assertTrue($auditor->fresh()->hasPermissionTo('Restore:Employee'));
        $this->assertTrue($user->fresh()->hasDirectPermission('Restore:Employee'));
    }

    public function test_prune_with_force_deletes_exactly_the_stale_rows(): void
    {
        [$auditor, $user] = $this->leaveStaleRowsBehind();
        $apiRows = Permission::query()->where('guard_name', 'api')->pluck('name')->all();

        $catalogOf = fn (Role $role): array => $role->permissions()->pluck('name')
            ->filter(fn (string $name): bool => in_array($name, RolePermissions::all(), true))->sort()->values()->all();
        $before = Role::query()->where('guard_name', 'web')->get()->mapWithKeys(fn (Role $role): array => [$role->name => $catalogOf($role)])->all();
        $this->assertSame(['Update:User', 'ViewAny:Approver'], $before['Auditor']);

        $this->artisan('permissions:prune-stale', ['--force' => true])
            ->expectsOutputToContain('9 permission usang dihapus.')
            ->assertExitCode(0);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertEqualsCanonicalizing(RolePermissions::all(), Permission::query()->where('guard_name', 'web')->pluck('name')->all());
        $this->assertSame($apiRows, Permission::query()->where('guard_name', 'api')->pluck('name')->all());
        $this->assertSame(['Restore:Employee', 'ViewAny:Shift'], $apiRows);

        foreach (Role::query()->where('guard_name', 'web')->get() as $role) {
            $this->assertSame($before[$role->name], $role->permissions()->pluck('name')->sort()->values()->all(), $role->name);
        }

        $this->assertSame(['Update:User'], $user->fresh()->getDirectPermissions()->pluck('name')->all());
        $permissionIds = Permission::query()->pluck('id');
        $this->assertSame(0, DB::table('role_has_permissions')->whereNotIn('permission_id', $permissionIds)->count());
        $this->assertSame(0, DB::table('model_has_permissions')->whereNotIn('permission_id', $permissionIds)->count());

        // Nothing comes back: the sync has nothing to create or attach, and saving a role keeps it as it is.
        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('0 permission dibuat, 0 permission dipasang ke role Superadmin.')
            ->assertSuccessful();
        $this->artisan('permissions:prune-stale')->expectsOutputToContain('Tidak ada permission usang.')->assertSuccessful();

        $superadmin = User::factory()->create();
        $superadmin->assignRole(SystemRole::Superadmin->value);
        $this->actingAs($superadmin);

        foreach ([SystemRole::Superadmin->value, SystemRole::Admin->value, 'Auditor'] as $name) {
            $role = Role::findByName($name);
            $held = $role->permissions()->pluck('name')->sort()->values()->all();

            Livewire::test(EditRole::class, ['record' => $role->id])->call('save')->assertHasNoFormErrors();

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->assertSame($held, $role->permissions()->pluck('name')->sort()->values()->all(), $name);
        }

        $this->assertSame(
            Permission::query()->where('guard_name', 'web')->count(),
            Role::findByName(SystemRole::Superadmin->value)->permissions()->count(),
        );
    }

    public function test_audit_prints_every_block_and_writes_nothing(): void
    {
        [$auditor, $user] = $this->leaveStaleRowsBehind();
        $auditor->givePermissionTo(['View:Horizon', 'Update:Role', 'DeleteAny:Role', 'Assign:BOD']);
        $user->givePermissionTo('Impersonate:User');
        Role::findByName(SystemRole::Koordinator->value)->givePermissionTo('Create:Company');

        $superadmin = User::factory()->create();
        $superadmin->assignRole(SystemRole::Superadmin->value);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $counts = $this->rowCounts();
        Bus::fake();
        Queue::fake();

        $this->assertSame(0, Artisan::call('foundation:audit'));
        $output = Artisan::output();

        foreach ([
            '== APP_ENV ==',
            '== Cache, antrean, dan prefix (nilai config) ==',
            '== Tabel permission ==',
            '== Role super dan jumlah pemegangnya ==',
            '== Role selain role super yang memegang permission *:Role ==',
            '== Pemegang View:Horizon, View:LogViewer, Download:LogViewer, Delete:LogViewer, Impersonate:User ==',
            '== Jumlah permission usang (lihat permissions:prune-stale) ==',
            '== Baris Assign:% (yang benar Assign:BOD, bukan Assign:Bod) ==',
            '== Role pemegang Assign:BOD dan *:ApprovalFlow ==',
            '== Role selain PIC dan role super pemegang Create/Delete/DeleteAny:Company ==',
            '== Pemegang ViewAny:Approver (rute API /master/approvers) ==',
            '== Engine dan collation database ==',
            '== Dicek manual di server ==',
        ] as $title) {
            $this->assertStringContainsString($title, $output);
        }

        $this->assertStringContainsString('testing', $output);
        $this->assertStringContainsString('horizon.prefix', $output);
        $this->assertStringContainsString('Superadmin: 1 user', $output);
        $this->assertMatchesRegularExpression('/Update:Role\s+\|\s+Auditor\s/', $output);
        $this->assertMatchesRegularExpression('/DeleteAny:Role\s+\|\s+Auditor\s/', $output);
        $this->assertMatchesRegularExpression('/View:Horizon\s+\|\s+Auditor, Superadmin\s+\|\s+-\s/', $output);
        $this->assertMatchesRegularExpression('/Impersonate:User\s+\|\s+Superadmin\s+\|\s+#'.$user->id.' '.preg_quote($user->name, '/').'\s/', $output);
        $this->assertMatchesRegularExpression('/usang \(lihat permissions:prune-stale\) ==\s+9\s/', $output);
        $this->assertMatchesRegularExpression('/Assign:Bod\s+\|\s+USANG: salah huruf, kode mengecek Assign:BOD\s+\|\s+Auditor, Superadmin\s/', $output);
        $this->assertMatchesRegularExpression('/Assign:BOD\s+\|\s+dikenal\s+\|\s+Admin, Auditor, Koordinator, Superadmin\s/', $output);
        $this->assertMatchesRegularExpression('/Create:ApprovalFlow\s+\|\s+Admin, Superadmin\s/', $output);
        $this->assertMatchesRegularExpression('/Create:Company\s+\|\s+Koordinator\s+\|\s+-\s/', $output);
        $this->assertDoesNotMatchRegularExpression('/Delete:Company\s+\|/', $output);
        $this->assertMatchesRegularExpression('/ViewAny:Approver\s+\|\s+Auditor, Superadmin\s+\|\s+-\s/', $output);
        $this->assertStringContainsString('dilewati: driver sqlite tidak punya engine dan collation tabel', $output);
        $this->assertStringContainsString('Sisa "Login sebagai" lama', $output);

        // People by id and name only.
        $this->assertStringNotContainsString($user->email, $output);
        $this->assertStringNotContainsString($superadmin->email, $output);

        $this->assertSame($counts, $this->rowCounts());
        $this->assertFalse(Cache::has(config('permission.cache.key')), 'The permission cache is not filled.');
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
    }

    public function test_audit_skips_what_it_cannot_read(): void
    {
        config(['permission.table_names.model_has_roles' => 'tabel_yang_tidak_ada']);

        $this->assertSame(0, Artisan::call('foundation:audit'));
        $output = Artisan::output();

        $this->assertStringContainsString('dilewati: tabel tabel_yang_tidak_ada tidak ada', $output);
        $this->assertStringContainsString('== APP_ENV ==', $output);
        $this->assertStringContainsString('== Dicek manual di server ==', $output);
        $this->assertStringNotContainsString('== Role super dan jumlah pemegangnya ==', $output);
    }

    /**
     * A role and an account holding stale and current permissions, stale rows held by the Superadmin
     * role (what permissions:sync-super-role does to them), and rows of another guard.
     *
     * @return array{0: Role, 1: User}
     */
    private function leaveStaleRowsBehind(): array
    {
        foreach (self::STALE as $name) {
            Permission::create(['name' => $name, 'guard_name' => 'web']);
        }

        Permission::create(['name' => 'Restore:Employee', 'guard_name' => 'api']);
        Permission::create(['name' => 'ViewAny:Shift', 'guard_name' => 'api']);

        $this->artisan('permissions:sync-super-role')->assertSuccessful();

        $auditor = Role::create(['name' => 'Auditor']);
        $auditor->givePermissionTo(['Restore:Employee', 'Assign:Bod', 'Update:User', 'ViewAny:Approver']);

        $user = User::factory()->create();
        $user->givePermissionTo(['Restore:Employee', 'Update:User']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return [$auditor, $user];
    }

    /**
     * @return array<string, int>
     */
    private function rowCounts(): array
    {
        return collect(Schema::getTableListing(schemaQualified: false))
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])
            ->all();
    }
}
