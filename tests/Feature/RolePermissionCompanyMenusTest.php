<?php

namespace Tests\Feature;

use App\Enums\DataScope;
use App\Filament\Resources\CompanyLocationResource;
use App\Filament\Resources\CompanyResource;
use App\Filament\Resources\DivisionResource;
use App\Filament\Resources\JobLevelResource;
use App\Filament\Resources\JobTitleResource;
use App\Models\Company;
use App\Models\CompanyLocation;
use App\Models\Division;
use App\Models\JobLevel;
use App\Models\JobTitle;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Badan Usaha, Divisi, Lokasi, Tingkat Jabatan and Posisi follow the Roles page: a role such as BOD given a
 * menu there gets what an Admin with the same data access could do, one action per checkbox, never more.
 */
class RolePermissionCompanyMenusTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Company $companyA;

    private Company $companyB;

    private Company $otherClientCompany;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Superadmin', 'Admin', 'BOD'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->tenant = Tenant::factory()->create();
        $this->companyA = Company::create(['tenant_id' => $this->tenant->id, 'name' => 'PT A', 'code' => 'A', 'is_active' => true]);
        $this->companyB = Company::create(['tenant_id' => $this->tenant->id, 'name' => 'PT B', 'code' => 'B', 'is_active' => true]);
        $this->otherClientCompany = Company::create(['tenant_id' => Tenant::factory()->create()->id, 'name' => 'PT Lain', 'code' => 'X', 'is_active' => true]);
    }

    public function test_bod_without_permissions_sees_none_of_the_menus(): void
    {
        $this->actingAs($this->bod(DataScope::All));

        $this->assertFalse(CompanyResource::canViewAny());
        $this->assertFalse(DivisionResource::canViewAny());
        $this->assertFalse(CompanyLocationResource::canViewAny());
        $this->assertFalse(JobLevelResource::canViewAny());
        $this->assertFalse(JobTitleResource::canViewAny());
    }

    public function test_bod_given_the_menus_sees_only_the_companies_of_their_data_access(): void
    {
        $divisionA = Division::create(['company_id' => $this->companyA->id, 'name' => 'Toko A', 'is_active' => true]);
        $divisionB = Division::create(['company_id' => $this->companyB->id, 'name' => 'Toko B', 'is_active' => true]);
        $otherDivision = Division::create(['company_id' => $this->otherClientCompany->id, 'name' => 'Toko X', 'is_active' => true]);
        $locationA = $this->location($this->companyA);
        $locationB = $this->location($this->companyB);

        $this->actingAs($this->bod(DataScope::Companies, [$this->companyA->id], [
            'ViewAny:Company', 'ViewAny:Division', 'ViewAny:CompanyLocation',
        ]));

        $this->assertTrue(CompanyResource::canViewAny());
        $this->assertTrue(DivisionResource::canViewAny());
        $this->assertTrue(CompanyLocationResource::canViewAny());

        $this->assertSame([$this->companyA->id], CompanyResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$divisionA->id], DivisionResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$locationA->id], CompanyLocationResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($divisionB->id, DivisionResource::getEloquentQuery()->pluck('id'));
        $this->assertNotContains($otherDivision->id, DivisionResource::getEloquentQuery()->pluck('id'));
        $this->assertNotContains($locationB->id, CompanyLocationResource::getEloquentQuery()->pluck('id'));
        $this->assertSame([$this->companyA->id], array_keys(DivisionResource::managedCompanyOptions()));
    }

    public function test_data_access_semua_reaches_every_company_of_the_client_but_never_another_client(): void
    {
        $this->actingAs($this->bod(DataScope::All, permissions: ['ViewAny:Company']));

        $companyIds = CompanyResource::getEloquentQuery()->pluck('id')->sort()->values()->all();

        $this->assertSame([$this->companyA->id, $this->companyB->id], $companyIds);
    }

    public function test_division_or_own_data_access_reaches_no_company_settings_even_with_the_permission(): void
    {
        $division = Division::create(['company_id' => $this->companyA->id, 'name' => 'Toko A', 'is_active' => true]);

        $this->actingAs($this->bod(DataScope::Divisions, divisionIds: [$division->id], permissions: ['ViewAny:Division']));
        $this->assertFalse(DivisionResource::canViewAny());
        $this->assertSame([], DivisionResource::getEloquentQuery()->pluck('id')->all());

        $this->actingAs($this->bod(DataScope::Own, permissions: ['ViewAny:Division']));
        $this->assertFalse(DivisionResource::canViewAny());
    }

    public function test_view_permission_alone_does_not_allow_changes(): void
    {
        $division = Division::create(['company_id' => $this->companyA->id, 'name' => 'Toko A', 'is_active' => true]);
        $location = $this->location($this->companyA);

        $this->actingAs($this->bod(DataScope::Companies, [$this->companyA->id], [
            'ViewAny:Company', 'ViewAny:Division', 'ViewAny:CompanyLocation',
        ]));

        $this->assertFalse(DivisionResource::canCreate());
        $this->assertFalse(DivisionResource::canEdit($division));
        $this->assertFalse(DivisionResource::canDelete($division));
        $this->assertFalse(CompanyLocationResource::canCreate());
        $this->assertFalse(CompanyLocationResource::canEdit($location));
        $this->assertFalse(CompanyLocationResource::canDeleteAny());
        $this->assertFalse(CompanyResource::canEdit($this->companyA));
    }

    public function test_each_checkbox_grants_its_action_but_never_more_than_an_admin(): void
    {
        $division = Division::create(['company_id' => $this->companyA->id, 'name' => 'Toko A', 'is_active' => true]);
        $location = $this->location($this->companyA);

        $this->actingAs($this->bod(DataScope::Companies, [$this->companyA->id], [
            'ViewAny:Division', 'Create:Division', 'Update:Division', 'Delete:Division', 'DeleteAny:Division',
            'ViewAny:CompanyLocation', 'Create:CompanyLocation', 'Update:CompanyLocation',
            'ViewAny:Company', 'Create:Company', 'Update:Company', 'Delete:Company', 'DeleteAny:Company',
            'ViewAny:JobLevel', 'Create:JobLevel', 'Update:JobLevel', 'Delete:JobLevel',
            'ViewAny:JobTitle', 'Create:JobTitle', 'Update:JobTitle', 'Delete:JobTitle',
        ]));

        $this->assertTrue(DivisionResource::canCreate());
        $this->assertTrue(DivisionResource::canEdit($division));
        $this->assertTrue(DivisionResource::canDelete($division));
        $this->assertTrue(CompanyLocationResource::canCreate());
        $this->assertTrue(CompanyLocationResource::canEdit($location));
        $this->assertFalse(CompanyLocationResource::canDelete($location), 'Delete:CompanyLocation was not given.');

        $this->assertTrue(CompanyResource::canEdit($this->companyA));
        // Adding and removing a Badan Usaha follow "Create:Company" / "Delete:Company", inside the account's own Klien.
        $this->assertTrue(CompanyResource::canCreate());
        $this->assertTrue(CompanyResource::canDelete($this->companyA));
        $this->assertFalse(CompanyResource::canDelete($this->companyB), 'Never a company outside the data access.');

        // Shared by every client: visible, but only the Superadmin changes it.
        $jobLevel = JobLevel::create(['name' => 'Staff', 'level_order' => 1]);
        $jobTitle = JobTitle::create(['name' => 'Kasir']);
        $this->assertTrue(JobLevelResource::canViewAny());
        $this->assertTrue(JobTitleResource::canViewAny());
        $this->assertFalse(JobLevelResource::canCreate());
        $this->assertFalse(JobLevelResource::canEdit($jobLevel));
        // "Create:JobTitle" adds titles for divisions of the own Klien; shared titles stay with the Superadmin.
        $this->assertTrue(JobTitleResource::canCreate());
        $this->assertFalse(JobTitleResource::canEdit($jobTitle));
        $this->assertFalse(JobTitleResource::canDelete($jobTitle));
        $this->assertTrue(JobTitleResource::canDelete(JobTitle::create(['name' => 'Kasir A', 'division_id' => $division->id])));
    }

    public function test_admin_access_is_unchanged_without_any_permission(): void
    {
        $division = Division::create(['company_id' => $this->companyA->id, 'name' => 'Toko A', 'is_active' => true]);
        $admin = $this->account('Admin', DataScope::Companies, [$this->companyA->id]);

        $this->actingAs($admin);

        $this->assertTrue(DivisionResource::canViewAny());
        $this->assertTrue(DivisionResource::canCreate());
        $this->assertTrue(DivisionResource::canEdit($division));
        $this->assertTrue(CompanyResource::canEdit($this->companyA));
        $this->assertSame([$division->id], DivisionResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_bod_with_the_menu_opens_the_division_list_page(): void
    {
        Division::create(['company_id' => $this->companyA->id, 'name' => 'Toko A', 'is_active' => true]);

        $this->actingAs($this->bod(DataScope::Companies, [$this->companyA->id], ['ViewAny:Division']));

        $this->get(DivisionResource::getUrl('index'))->assertOk()->assertSee('Toko A');
        $this->get(DivisionResource::getUrl('create'))->assertForbidden();
    }

    /**
     * @param  list<int>  $companyIds
     * @param  list<int>  $divisionIds
     * @param  list<string>  $permissions
     */
    private function bod(DataScope $scope, array $companyIds = [], array $permissions = [], array $divisionIds = []): User
    {
        $role = Role::findByName('BOD', 'web');
        $role->syncPermissions(array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), $permissions));

        return $this->account('BOD', $scope, $companyIds, $divisionIds);
    }

    /**
     * @param  list<int>  $companyIds
     * @param  list<int>  $divisionIds
     */
    private function account(string $role, DataScope $scope, array $companyIds = [], array $divisionIds = []): User
    {
        $user = User::factory()->create(['is_active' => true, 'tenant_id' => $this->tenant->id]);
        $user->assignRole($role);
        $user->grantDataAccess($scope, companyIds: $companyIds, divisionIds: $divisionIds);

        return $user->fresh();
    }

    private function location(Company $company): CompanyLocation
    {
        return CompanyLocation::create([
            'company_id' => $company->id,
            'name' => 'Outlet '.$company->code,
            'latitude' => -6.2,
            'longitude' => 106.8,
            'is_active' => true,
        ]);
    }
}
