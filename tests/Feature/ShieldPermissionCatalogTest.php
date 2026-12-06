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
use Tests\TestCase;

/**
 * Saving a role on the Roles page keeps only the permissions that page offers, so every permission
 * the code hands out by default must be offered there under exactly the same name.
 */
class ShieldPermissionCatalogTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_saving_a_system_role_unchanged_keeps_its_permissions(): void
    {
        $superadmin = User::factory()->create();
        $superadmin->assignRole(SystemRole::Superadmin->value);
        $this->actingAs($superadmin);

        foreach ([SystemRole::Admin, SystemRole::Koordinator, SystemRole::Pic] as $systemRole) {
            $role = Role::findByName($systemRole->value);
            $before = $role->permissions()->pluck('name')->sort()->values()->all();
            $this->assertNotEmpty($before);

            Livewire::test(EditRole::class, ['record' => $role->id])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame($before, $role->permissions()->pluck('name')->sort()->values()->all(), $systemRole->value);
        }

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
