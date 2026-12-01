<?php

namespace Tests\Feature;

use App\Enums\DataScope;
use App\Filament\Pages\ApprovalSaya;
use App\Filament\Pages\LaporanAbsensi;
use App\Filament\Resources\EmployeeResource;
use App\Filament\Resources\LeaveRequests\LeaveRequestResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\Company;
use App\Models\Division;
use App\Models\Employee;
use App\Models\JobLevel;
use App\Models\JobTitle;
use App\Models\Tenant;
use App\Models\User;
use App\Support\RolePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Access is decided by permissions only: a role with any name gets exactly the menus and actions ticked
 * for it on the Roles page, for the data its Akses Data and Klien reach.
 */
class PermissionBasedAccessTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Company $companyA;

    private Company $companyB;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Superadmin', 'Admin', 'PIC', 'Koordinator', 'BOD', 'Approver', 'Employee', 'Intern', 'Freelancer'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->tenant = Tenant::factory()->create();
        $this->companyA = Company::create(['tenant_id' => $this->tenant->id, 'name' => 'PT A', 'code' => 'A', 'is_active' => true]);
        $this->companyB = Company::create(['tenant_id' => $this->tenant->id, 'name' => 'PT B', 'code' => 'B', 'is_active' => true]);
    }

    public function test_a_custom_role_gets_only_the_menus_ticked_for_it(): void
    {
        $this->actingAs($this->accountWithCustomRole(['ViewAny:Employee', 'View:LaporanAbsensi'], DataScope::Companies, [$this->companyA->id]));

        $this->assertTrue(EmployeeResource::canViewAny());
        $this->assertTrue(LaporanAbsensi::canAccess());
        $this->assertFalse(EmployeeResource::canCreate(), 'Create:Employee was not ticked.');
        $this->assertFalse(LeaveRequestResource::canViewAny());
        $this->assertFalse(ApprovalSaya::canAccess());
        $this->assertFalse(UserResource::canViewAny());
    }

    public function test_a_permission_only_applies_to_the_data_access_of_the_account(): void
    {
        $inReach = $this->employee($this->companyA, 'A-001');
        $outOfReach = $this->employee($this->companyB, 'B-001');
        $otherClient = $this->employee(Company::create(['tenant_id' => Tenant::factory()->create()->id, 'name' => 'PT X', 'code' => 'X', 'is_active' => true]), 'X-001');

        $this->actingAs($this->accountWithCustomRole(['ViewAny:Employee'], DataScope::Companies, [$this->companyA->id]));

        $visible = EmployeeResource::getEloquentQuery()->pluck('id')->all();

        $this->assertSame([$inReach->id], $visible);
        $this->assertNotContains($outOfReach->id, $visible);
        $this->assertNotContains($otherClient->id, $visible);
    }

    public function test_without_reach_a_permission_opens_nothing(): void
    {
        $this->actingAs($this->accountWithCustomRole(['ViewAny:Employee'], DataScope::Own));

        $this->assertFalse(EmployeeResource::canViewAny(), 'Akses Data "Pribadi" reaches no other worker.');
    }

    public function test_unticking_a_permission_closes_the_menu_and_the_api(): void
    {
        $this->employee($this->companyA, 'A-001');
        $user = $this->accountWithCustomRole(['ViewAny:Employee'], DataScope::Companies, [$this->companyA->id]);

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/master/employees')->assertOk();

        Role::findByName('HRD Cabang', 'web')->revokePermissionTo('ViewAny:Employee');
        $user->unsetRelation('roles')->unsetRelation('permissions');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->getJson('/api/v1/master/employees')->assertForbidden();
        $this->actingAs($user);
        $this->assertFalse(EmployeeResource::canViewAny());
    }

    public function test_assign_permissions_decide_which_roles_an_account_hands_out(): void
    {
        $admin = $this->account('Admin', DataScope::All);
        $this->actingAs($admin);

        $roles = array_keys(UserResource::assignableRoleOptions());
        $this->assertContains('Koordinator', $roles);
        $this->assertContains('Employee', $roles);
        $this->assertNotContains('Admin', $roles, 'Only the PIC hands out Admin by default.');
        $this->assertNotContains('PIC', $roles);
        $this->assertNotContains('Superadmin', $roles);

        Role::findByName('Admin', 'web')->givePermissionTo(RolePermissions::assign('Admin'));
        $admin->unsetRelation('roles')->unsetRelation('permissions');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertContains('Admin', array_keys(UserResource::assignableRoleOptions()));
        $this->assertNotContains('PIC', array_keys(UserResource::assignableRoleOptions()), 'PIC is never handed out by a client account.');
    }

    public function test_defaults_keep_what_was_already_ticked(): void
    {
        $bod = Role::findByName('BOD', 'web');
        $bod->givePermissionTo('ViewAny:Company');
        $bod->revokePermissionTo('View:ApprovalSaya');

        RolePermissions::syncDefaults($bod);

        $names = $bod->fresh()->permissions->pluck('name');
        $this->assertTrue($names->contains('ViewAny:Company'), 'A permission ticked on the Roles page stays.');
        $this->assertTrue($names->contains('View:ApprovalSaya'), 'A missing default comes back.');
    }

    public function test_every_system_role_has_its_defaults(): void
    {
        foreach (RolePermissions::defaults() as $roleName => $permissions) {
            $granted = Role::findByName($roleName, 'web')->permissions->pluck('name')->all();

            $this->assertSame([], array_values(array_diff($permissions, $granted)), "{$roleName} misses default permissions.");
        }

        $this->assertSame(Permission::count(), Role::findByName('Superadmin', 'web')->permissions()->count());
    }

    /**
     * @param  list<string>  $permissions
     * @param  list<int>  $companyIds
     */
    private function accountWithCustomRole(array $permissions, DataScope $scope, array $companyIds = []): User
    {
        $role = Role::findOrCreate('HRD Cabang', 'web');
        $role->syncPermissions(array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), $permissions));

        return $this->account('HRD Cabang', $scope, $companyIds);
    }

    /**
     * @param  list<int>  $companyIds
     */
    private function account(string $role, DataScope $scope, array $companyIds = []): User
    {
        $user = User::factory()->create(['is_active' => true, 'tenant_id' => $this->tenant->id]);
        $user->assignRole($role);
        $user->grantDataAccess($scope, companyIds: $companyIds);

        return $user->fresh();
    }

    private function employee(Company $company, string $nip): Employee
    {
        $division = Division::create(['company_id' => $company->id, 'name' => 'Toko '.$nip, 'is_active' => true]);

        return Employee::create([
            'company_id' => $company->id,
            'division_id' => $division->id,
            'job_level_id' => JobLevel::firstOrCreate(['name' => 'Staff'], ['level_order' => 1])->id,
            'job_title_id' => JobTitle::firstOrCreate(['name' => 'Kasir'])->id,
            'nip' => $nip,
            'full_name' => 'Pekerja '.$nip,
            'join_date' => now()->toDateString(),
            'status' => 'active',
        ]);
    }
}
