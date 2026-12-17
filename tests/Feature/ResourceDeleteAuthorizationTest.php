<?php

namespace Tests\Feature;

use App\Enums\DataScope;
use App\Enums\SystemRole;
use App\Filament\Concerns\EnforcesResourceDeleteAuthorization;
use App\Filament\Pages\LaporanAbsensi;
use App\Filament\Resources\ApprovalFlows\Pages\EditApprovalFlow;
use App\Filament\Resources\ApprovalFlows\RelationManagers\DivisionApprovalFlowsRelationManager;
use App\Filament\Resources\EmployeeResource\Pages\EditEmployee;
use App\Filament\Resources\EmployeeResource\Pages\ListEmployees;
use App\Filament\Resources\FreelanceResource\Pages\ListFreelancers;
use App\Filament\Resources\JobLevelResource\Pages\ListJobLevels;
use App\Filament\Resources\JobTitleResource\Pages\ListJobTitles;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\ApprovalFlow;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\Company;
use App\Models\Division;
use App\Models\Employee;
use App\Models\Freelancer;
use App\Models\JobLevel;
use App\Models\JobTitle;
use App\Models\Tenant;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Resources\Resource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Filament 5 forwards canCreate()/canEdit()/canView() overrides, but skips canDelete() and
 * canDeleteAny(). Every resource enforces its canDelete*() rules on table, header and bulk delete
 * actions, and DeleteBulkAction authorizes individual selected records.
 */
class ResourceDeleteAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Company $company;

    private Division $division;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate(SystemRole::Superadmin->value, 'web');

        $this->tenant = Tenant::factory()->create();
        $this->company = Company::create(['tenant_id' => $this->tenant->id, 'name' => 'PT Uji', 'code' => 'UJI', 'is_active' => true]);
        $this->division = Division::create(['company_id' => $this->company->id, 'name' => 'Divisi Uji', 'is_active' => true]);
    }

    public function test_read_and_edit_only_users_cannot_see_or_run_worker_delete_actions(): void
    {
        $jobLevel = JobLevel::create(['name' => 'Staff', 'level_order' => 1]);
        $jobTitle = JobTitle::create(['name' => 'Kasir', 'division_id' => $this->division->id]);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'division_id' => $this->division->id,
            'job_level_id' => $jobLevel->id,
            'job_title_id' => $jobTitle->id,
            'nip' => 'EMP-DEL-1',
            'full_name' => 'Karyawan Tetap Aman',
            'status' => 'active',
        ]);
        $freelancer = Freelancer::create([
            'company_id' => $this->company->id,
            'division_id' => $this->division->id,
            'full_name' => 'Freelancer Tetap Aman',
            'status' => 'active',
        ]);

        $this->actingAs($this->account(['ViewAny:Employee', 'View:Employee', 'ViewAny:Freelancer', 'View:Freelancer'], 'HR Baca'));

        Livewire::test(ListEmployees::class)
            ->assertActionHidden(TestAction::make('delete')->table($employee))
            ->assertActionHidden(TestAction::make('delete')->table()->bulk())
            ->selectTableRecords([$employee->getKey()])
            ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => $employee->getKey()])
            ->call('callMountedAction')
            ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])
            ->call('callMountedAction');

        Livewire::test(ListFreelancers::class)
            ->assertActionHidden(TestAction::make('delete')->table($freelancer))
            ->assertActionHidden(TestAction::make('delete')->table()->bulk())
            ->selectTableRecords([$freelancer->getKey()])
            ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => $freelancer->getKey()])
            ->call('callMountedAction')
            ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])
            ->call('callMountedAction');

        $this->assertNotNull(Employee::query()->find($employee->id));
        $this->assertNotNull(Freelancer::query()->find($freelancer->id));

        $this->actingAs($this->account(['ViewAny:Employee', 'View:Employee', 'Update:Employee'], 'HR Ubah'));

        Livewire::test(EditEmployee::class, ['record' => $employee->getRouteKey()])
            ->assertActionHidden('delete')
            ->call('mountAction', 'delete')
            ->call('callMountedAction');

        $this->assertNotNull(Employee::query()->find($employee->id));
    }

    public function test_non_superadmin_cannot_delete_or_bulk_delete_job_levels_even_with_permissions(): void
    {
        $jobLevel = JobLevel::create(['name' => 'Manager', 'level_order' => 5]);

        $this->actingAs($this->account(['ViewAny:JobLevel', 'View:JobLevel', 'Delete:JobLevel', 'DeleteAny:JobLevel'], 'Admin Jabatan'));

        Livewire::test(ListJobLevels::class)
            ->assertActionHidden(TestAction::make('delete')->table($jobLevel))
            ->assertActionHidden(TestAction::make('delete')->table()->bulk())
            ->selectTableRecords([$jobLevel->getKey()])
            ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => $jobLevel->getKey()])
            ->call('callMountedAction')
            ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])
            ->call('callMountedAction');

        $this->assertNotNull(JobLevel::query()->find($jobLevel->id));
    }

    public function test_tenant_admin_cannot_delete_shared_job_title_but_can_delete_own_division_title(): void
    {
        $shared = JobTitle::create(['name' => 'Posisi Bersama']);
        $owned = JobTitle::create(['name' => 'Posisi Divisi', 'division_id' => $this->division->id]);

        $this->actingAs($this->account(['ViewAny:JobTitle', 'View:JobTitle', 'Delete:JobTitle', 'DeleteAny:JobTitle'], 'Admin Posisi'));

        Livewire::test(ListJobTitles::class)
            ->assertActionHidden(TestAction::make('delete')->table($shared))
            ->assertActionVisible(TestAction::make('delete')->table($owned))
            ->selectTableRecords([$shared->getKey()])
            ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => $shared->getKey()])
            ->call('callMountedAction')
            ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])
            ->call('callMountedAction');

        $this->assertNotNull(JobTitle::query()->find($shared->id));

        Livewire::test(ListJobTitles::class)
            ->callAction(TestAction::make('delete')->table($owned));

        $this->assertNull(JobTitle::query()->find($owned->id));
    }

    public function test_user_list_hides_delete_without_permission_and_bulk_delete_protects_superadmin(): void
    {
        $superadmin = User::factory()->create(['tenant_id' => null, 'is_active' => true, 'data_scope' => DataScope::All]);
        $superadmin->assignRole(SystemRole::Superadmin->value);

        $target = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true, 'data_scope' => DataScope::All]);

        $viewer = $this->account(['ViewAny:User', 'View:User'], 'Viewer Akun', DataScope::All);
        $this->actingAs($viewer);

        Livewire::test(ListUsers::class)
            ->assertActionHidden(TestAction::make('delete')->table($target))
            ->assertActionHidden(TestAction::make('delete')->table()->bulk())
            ->selectTableRecords([$target->getKey()])
            ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => $target->getKey()])
            ->call('callMountedAction')
            ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])
            ->call('callMountedAction');

        $this->assertNotNull(User::query()->find($target->id));

        $deleter = $this->account(['ViewAny:User', 'View:User', 'Delete:User', 'DeleteAny:User'], 'Deleter Akun', DataScope::All);
        $this->actingAs($deleter);

        Livewire::test(ListUsers::class)
            ->set('selectedTableRecords', [(string) $superadmin->getKey()])
            ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])
            ->call('callMountedAction')
            ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => $superadmin->getKey()])
            ->call('callMountedAction');

        $this->assertNotNull(User::query()->find($superadmin->id));
    }

    public function test_every_filament_resource_enforces_delete_authorization(): void
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Filament/Resources')));
        $missing = [];

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace([app_path().DIRECTORY_SEPARATOR, DIRECTORY_SEPARATOR, '.php'], ['', '\\', ''], $file->getPathname());
            $class = 'App\\'.$relative;

            if (! class_exists($class) || ! is_subclass_of($class, Resource::class)) {
                continue;
            }

            if (! in_array(EnforcesResourceDeleteAuthorization::class, class_uses_recursive($class), true)) {
                $missing[] = $class;
            }
        }

        $this->assertSame([], $missing, 'Every resource must use EnforcesResourceDeleteAuthorization.');
    }

    public function test_laporan_absensi_bulk_and_row_delete_enforce_attendance_delete_authorization(): void
    {
        $jobLevel = JobLevel::create(['name' => 'Staff', 'level_order' => 1]);
        $jobTitle = JobTitle::create(['name' => 'Kasir', 'division_id' => $this->division->id]);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'division_id' => $this->division->id,
            'job_level_id' => $jobLevel->id,
            'job_title_id' => $jobTitle->id,
            'nip' => 'EMP-LAP-1',
            'full_name' => 'Karyawan Laporan',
            'status' => 'active',
        ]);
        $attendance = Attendance::create([
            'employee_id' => $employee->id,
            'date' => today()->toDateString(),
            'check_in' => today()->setTime(8, 0),
            'status' => 'on_time',
        ]);

        $this->actingAs($this->account(['View:LaporanAbsensi'], 'Viewer Laporan'));

        Livewire::test(LaporanAbsensi::class)
            ->assertActionHidden(TestAction::make('delete')->table($attendance))
            ->assertActionHidden(TestAction::make('delete')->table()->bulk())
            ->selectTableRecords([$attendance->getKey()])
            ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => $attendance->getKey()])
            ->call('callMountedAction')
            ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])
            ->call('callMountedAction');

        $this->assertNotNull(Attendance::query()->find($attendance->id));

        $this->actingAs($this->account(['View:LaporanAbsensi', 'DeleteAny:Attendance'], 'Bulk Tanpa Delete'));

        Livewire::test(LaporanAbsensi::class)
            ->assertActionHidden(TestAction::make('delete')->table($attendance))
            ->assertActionVisible(TestAction::make('delete')->table()->bulk())
            ->selectTableRecords([$attendance->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk());

        $this->assertNotNull(Attendance::query()->find($attendance->id));

        $superadmin = User::factory()->create(['tenant_id' => null, 'is_active' => true, 'data_scope' => DataScope::All]);
        $superadmin->assignRole(SystemRole::Superadmin->value);
        $this->actingAs($superadmin);

        Livewire::test(LaporanAbsensi::class)
            ->selectTableRecords([$attendance->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk());

        $this->assertNull(Attendance::query()->find($attendance->id));
        $this->assertSame(1, AttendanceCorrection::query()->where('employee_id', $employee->id)->where('origin', AttendanceCorrection::ORIGIN_ADMIN)->count());
    }

    public function test_division_approval_rule_delete_requires_delete_approval_flow_permission(): void
    {
        $rule = ApprovalFlow::create([
            'company_id' => $this->company->id,
            'division_id' => $this->division->id,
            'request_type' => 'leave',
            'step_order' => 1,
            'name' => 'Tahap Koordinator',
            'approver_type' => 'role',
            'approver_role' => 'Koordinator',
        ]);

        $editor = $this->account(['ViewAny:ApprovalFlow', 'Update:ApprovalFlow'], 'Editor Alur');
        $this->actingAs($editor);

        Livewire::test(DivisionApprovalFlowsRelationManager::class, ['ownerRecord' => $this->company, 'pageClass' => EditApprovalFlow::class])
            ->assertActionHidden(TestAction::make('deleteDivisionRule')->table($rule))
            ->call('mountAction', 'deleteDivisionRule', [], ['table' => true, 'recordKey' => $rule->getKey()])
            ->call('callMountedAction');

        $this->assertNotNull(ApprovalFlow::query()->find($rule->id));

        $deleter = $this->account(['ViewAny:ApprovalFlow', 'Update:ApprovalFlow', 'Delete:ApprovalFlow'], 'Penghapus Alur');
        $this->actingAs($deleter);

        Livewire::test(DivisionApprovalFlowsRelationManager::class, ['ownerRecord' => $this->company, 'pageClass' => EditApprovalFlow::class])
            ->assertActionVisible(TestAction::make('deleteDivisionRule')->table($rule))
            ->callAction(TestAction::make('deleteDivisionRule')->table($rule));

        $this->assertNull(ApprovalFlow::query()->find($rule->id));
    }

    /**
     * @param  list<string>  $permissions
     */
    private function account(array $permissions, string $roleName, DataScope $scope = DataScope::Companies): User
    {
        $role = Role::findOrCreate($roleName, 'web');
        $role->syncPermissions(array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), $permissions));

        $user = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true]);
        $user->assignRole($roleName);
        $user->grantDataAccess($scope, companyIds: $scope === DataScope::Companies ? [$this->company->id] : []);

        return $user->fresh();
    }
}
