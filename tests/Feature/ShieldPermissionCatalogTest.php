<?php

namespace Tests\Feature;

use App\Enums\SystemRole;
use App\Models\User;
use App\Support\RolePermissions;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Saving a role on the Roles page keeps only the permissions that page offers, so every permission
 * the code hands out by default must be offered there under exactly the same name.
 */
class ShieldPermissionCatalogTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Offered on the Roles page for every resource because Shield merges policies.methods into each of
     * them, but no code checks these actions (nothing is soft deleted, replicated or reordered through a
     * permission). Pruning policies.methods would remove the boxes; that is left for later.
     */
    private const ACTIONS_OFFERED_BUT_NOT_ENFORCED = ['Restore', 'ForceDelete', 'ForceDeleteAny', 'RestoreAny', 'Replicate', 'Reorder'];

    /**
     * ApproverResource decides access by the approval inbox, not by these names; only "ViewAny:Approver"
     * is checked, by the master data API route.
     */
    private const KEYS_OFFERED_BUT_NOT_ENFORCED = ['View:Approver', 'Create:Approver', 'Update:Approver', 'Delete:Approver', 'DeleteAny:Approver'];

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RoleSeeder::class);
    }

    public function test_every_default_permission_is_offered_on_the_roles_page(): void
    {
        $offered = $this->offeredOnTheRolesPage();

        foreach (RolePermissions::defaults() as $role => $permissions) {
            $this->assertSame([], array_values(array_diff($permissions, $offered)), "Not offered for {$role}");
        }

        $this->assertContains('Assign:BOD', $offered);
        $this->assertNotContains('Assign:Bod', $offered);
    }

    public function test_every_permission_the_code_knows_is_offered_on_the_roles_page_under_the_same_name(): void
    {
        $offered = $this->offeredOnTheRolesPage();
        $checked = $this->keysWrittenInCode();

        $this->assertContains('ViewAny:Approver', $checked);
        $this->assertContains('Impersonate:User', $checked);

        foreach ([...RolePermissions::all(), ...$checked] as $key) {
            $this->assertTrue(in_array($key, $offered, true), "{$key} is checked or granted by the code but not offered on the Roles page.");
        }
    }

    public function test_every_permission_offered_on_the_roles_page_is_one_the_code_knows(): void
    {
        $offered = $this->offeredOnTheRolesPage();
        $known = [...RolePermissions::all(), ...$this->keysWrittenInCode()];

        $this->assertSame(count($offered), count(array_unique($offered)));
        $this->assertSame($offered, FilamentShield::getEntitiesPermissions());

        foreach ($offered as $key) {
            $this->assertTrue(
                in_array($key, $known, true) || $this->isOfferedButNotEnforced($key),
                "{$key} is offered on the Roles page but the code does not know it.",
            );
        }

        // The allow-list must not hide a key that became real or is no longer offered.
        foreach (self::KEYS_OFFERED_BUT_NOT_ENFORCED as $key) {
            $this->assertTrue(in_array($key, $offered, true), "{$key} is no longer offered; remove it from the allow-list.");
        }

        foreach ($known as $key) {
            $this->assertFalse($this->isOfferedButNotEnforced($key), "{$key} is known to the code now; remove it from the allow-list.");
        }
    }

    public function test_approval_flow_permissions_are_not_offered_as_company_permissions(): void
    {
        $approvalFlow = collect(FilamentShield::getResources())
            ->first(fn (array $resource): bool => str_ends_with($resource['resourceFqcn'], 'ApprovalFlowResource'));

        $this->assertNotNull($approvalFlow);
        $this->assertNotEmpty($approvalFlow['permissions']);

        foreach (array_column($approvalFlow['permissions'], 'key') as $permission) {
            $this->assertStringEndsWith(':ApprovalFlow', $permission);
        }
    }

    public function test_saving_each_system_role_unchanged_keeps_its_permissions(): void
    {
        $superadmin = User::factory()->create();
        $superadmin->assignRole(SystemRole::Superadmin->value);
        $this->actingAs($superadmin);

        foreach (SystemRole::cases() as $systemRole) {
            $role = Role::findByName($systemRole->value);
            $before = $role->permissions()->pluck('name')->sort()->values()->all();
            $this->assertNotEmpty($before);

            Livewire::test(EditRole::class, ['record' => $role->id])
                ->call('save')
                ->assertHasNoFormErrors();

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->assertSame($before, $role->permissions()->pluck('name')->sort()->values()->all(), $systemRole->value);
        }

        // The Superadmin role still holds every permission after its own round trip.
        $this->assertSame(
            Permission::query()->where('guard_name', 'web')->count(),
            Role::findByName(SystemRole::Superadmin->value)->permissions()->count(),
        );

        $this->assertFalse(Permission::query()->where('name', 'Create:Company')->whereHas('roles', fn ($query) => $query->where('name', SystemRole::Admin->value))->exists());
        $this->assertSame(0, Permission::query()->get()->filter(fn (Permission $permission): bool => $permission->name === 'Assign:Bod')->count());
    }

    public function test_only_the_platform_owner_reads_roles_over_the_api(): void
    {
        Permission::findOrCreate('ViewAny:Role', 'web');
        $role = Role::create(['name' => 'Pengelola Role']);
        $role->givePermissionTo('ViewAny:Role');

        $holder = User::factory()->create();
        $holder->assignRole($role);
        Sanctum::actingAs($holder);

        $this->getJson('/api/v1/shield/roles')->assertForbidden();
        $this->getJson('/api/v1/shield/permissions')->assertForbidden();

        $superadmin = User::factory()->create();
        $superadmin->assignRole(SystemRole::Superadmin->value);
        Sanctum::actingAs($superadmin);

        $this->getJson('/api/v1/shield/roles')->assertOk();
        $this->getJson('/api/v1/shield/permissions')->assertOk();
    }

    /**
     * Permission names written out in app/ and routes/ ('Action:Subject', also behind "can:" in route
     * middleware). Names built at run time ("{$action}:JobTitle") are covered by RolePermissions::all().
     *
     * @return list<string>
     */
    private function keysWrittenInCode(): array
    {
        $keys = [];

        foreach (Finder::create()->files()->name('*.php')->in([app_path(), base_path('routes')]) as $file) {
            preg_match_all("/'(?:can:)?([A-Z][A-Za-z]*:[A-Z][A-Za-z]*)'/", $file->getContents(), $matches);
            $keys = [...$keys, ...$matches[1]];
        }

        return array_values(array_unique($keys));
    }

    private function isOfferedButNotEnforced(string $key): bool
    {
        return in_array($key, self::KEYS_OFFERED_BUT_NOT_ENFORCED, true)
            || in_array(explode(':', $key)[0], self::ACTIONS_OFFERED_BUT_NOT_ENFORCED, true);
    }

    /**
     * @return list<string>
     */
    private function offeredOnTheRolesPage(): array
    {
        return [
            ...collect(FilamentShield::getResources())->flatMap(fn (array $resource): array => array_column($resource['permissions'], 'key'))->all(),
            ...collect(FilamentShield::getPages())->flatMap(fn (array $page): array => array_keys($page['permissions']))->all(),
            ...collect(FilamentShield::getWidgets())->flatMap(fn (array $widget): array => array_keys($widget['permissions']))->all(),
            ...array_keys(FilamentShield::getCustomPermissions()),
        ];
    }
}
