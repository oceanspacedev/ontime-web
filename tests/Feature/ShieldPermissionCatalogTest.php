<?php

namespace Tests\Feature;

use App\Enums\SystemRole;
use App\Filament\Resources\TenantResource;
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

    /** Actions no code checks: nothing is soft deleted, replicated or reordered through a permission. */
    private const RETIRED_ACTIONS = ['Restore', 'ForceDelete', 'ForceDeleteAny', 'RestoreAny', 'Replicate', 'Reorder'];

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

        $this->assertSame(count($offered), count(array_unique($offered)));
        $this->assertSame($offered, FilamentShield::getEntitiesPermissions());

        // No allow-list: a box that RolePermissions::all() does not know is a box nothing checks.
        $this->assertSame([], array_values(array_diff($offered, RolePermissions::all())), 'Offered on the Roles page but unknown to the code.');
        $this->assertSame([], array_values(array_diff(RolePermissions::all(), $offered)), 'Known to the code but not offered on the Roles page.');
    }

    public function test_actions_nothing_checks_are_not_offered_for_any_resource(): void
    {
        $offered = $this->offeredOnTheRolesPage();

        $this->assertSame(['viewAny', 'view', 'create', 'update', 'delete', 'deleteAny'], config('filament-shield.policies.methods'));
        $this->assertNotEmpty(FilamentShield::getResources());

        foreach ($offered as $key) {
            $this->assertNotContains(explode(':', $key)[0], self::RETIRED_ACTIONS, $key);
            $this->assertFalse(RolePermissions::noLongerOffered($key), $key);
        }

        foreach (self::RETIRED_ACTIONS as $action) {
            foreach (['Employee', 'Company', 'User', 'Role', 'Approver', 'Tenant'] as $subject) {
                $this->assertNotContains("{$action}:{$subject}", RolePermissions::all());
                $this->assertTrue(RolePermissions::noLongerOffered("{$action}:{$subject}"), "{$action}:{$subject}");
            }
        }

        // What every resource keeps: the six actions the resources and the API routes check.
        foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete', 'DeleteAny'] as $action) {
            $this->assertContains("{$action}:Employee", $offered);
            $this->assertContains("{$action}:Company", $offered);
        }

        // The Role boxes are the methods of RolePolicy.
        $this->assertSame(['ViewAny:Role', 'View:Role', 'Create:Role', 'Update:Role', 'Delete:Role'], $this->offeredFor('RoleResource'));
        $this->assertTrue(RolePermissions::noLongerOffered('DeleteAny:Role'));
    }

    public function test_only_the_approver_permission_the_api_checks_is_offered(): void
    {
        $this->assertSame(['ViewAny:Approver'], $this->offeredFor('ApproverResource'));
        $this->assertSame('ViewAny:Approver', RolePermissions::VIEW_APPROVERS);
        $this->assertContains(RolePermissions::VIEW_APPROVERS, RolePermissions::all());
        $this->assertFalse(RolePermissions::noLongerOffered('ViewAny:Approver'));
        $this->assertFalse(RolePermissions::managedLocallyOnly('ViewAny:Approver'));

        foreach (['View:Approver', 'Create:Approver', 'Update:Approver', 'Delete:Approver', 'DeleteAny:Approver'] as $key) {
            $this->assertNotContains($key, $this->offeredOnTheRolesPage());
            $this->assertTrue(RolePermissions::noLongerOffered($key), $key);
        }

        // The role is not the resource: "Assign:Approver" and the Approver role keep their meaning.
        $this->assertFalse(RolePermissions::noLongerOffered('Assign:Approver'));
        $this->assertContains('Assign:Approver', $this->offeredOnTheRolesPage());

        // No role gets the approvers list by default: it is the Superadmin's, or ticked on the Roles page.
        foreach (RolePermissions::defaults() as $role => $permissions) {
            $this->assertNotContains('ViewAny:Approver', $permissions, $role);
        }

        $this->assertTrue(Role::findByName(SystemRole::Superadmin->value)->hasPermissionTo('ViewAny:Approver'));

        $admin = User::factory()->create();
        $admin->assignRole(SystemRole::Admin->value);
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/master/approvers')->assertForbidden();

        $holder = User::factory()->create();
        $holder->assignRole(SystemRole::Admin->value);
        $holder->givePermissionTo('ViewAny:Approver');
        Sanctum::actingAs($holder);
        $this->getJson('/api/v1/master/approvers')->assertOk();

        $superadmin = User::factory()->create();
        $superadmin->assignRole(SystemRole::Superadmin->value);
        Sanctum::actingAs($superadmin);
        $this->getJson('/api/v1/master/approvers')->assertOk();
    }

    public function test_klien_permissions_are_not_offered_and_klien_stay_with_the_superadmin(): void
    {
        $this->assertSame([], $this->offeredFor('TenantResource'));

        foreach ([...$this->offeredOnTheRolesPage(), ...RolePermissions::all()] as $key) {
            $this->assertStringEndsNotWith(':Tenant', $key);
        }

        foreach (['ViewAny:Tenant', 'Create:Tenant', 'DeleteAny:Tenant', 'Restore:Tenant'] as $key) {
            $this->assertTrue(RolePermissions::noLongerOffered($key), $key);
            $this->assertTrue(RolePermissions::managedLocallyOnly($key), $key);
        }

        // A leftover row changes nothing: the Klien menu asks who the account is, not what it holds.
        $admin = User::factory()->create();
        $admin->assignRole(SystemRole::Admin->value);

        foreach (['ViewAny:Tenant', 'Create:Tenant', 'Update:Tenant', 'Delete:Tenant', 'DeleteAny:Tenant'] as $key) {
            $admin->givePermissionTo(Permission::findOrCreate($key, 'web'));
        }

        $this->actingAs($admin);
        $this->assertFalse(TenantResource::canViewAny());
        $this->assertFalse(TenantResource::canCreate());
        $this->assertFalse(TenantResource::canDeleteAny());

        $superadmin = User::factory()->create();
        $superadmin->assignRole(SystemRole::Superadmin->value);
        $this->actingAs($superadmin);
        $this->assertTrue(TenantResource::canViewAny());
        $this->assertTrue(TenantResource::canCreate());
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

    /**
     * @return list<string>
     */
    private function offeredFor(string $resourceBasename): array
    {
        $resource = collect(FilamentShield::getResources())
            ->first(fn (array $resource): bool => class_basename($resource['resourceFqcn']) === $resourceBasename);

        return $resource === null ? [] : array_values(array_column($resource['permissions'], 'key'));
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
