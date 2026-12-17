<?php

namespace Tests\Feature;

use App\Enums\DataScope;
use App\Filament\Resources\EmployeeResource\Pages\ListEmployees;
use App\Filament\Resources\FreelanceResource\Pages\CreateFreelancer;
use App\Filament\Resources\FreelanceResource\Pages\ListFreelancers;
use App\Filament\Resources\InternResource\Pages\EditIntern;
use App\Models\Company;
use App\Models\Division;
use App\Models\Employee;
use App\Models\Freelancer;
use App\Models\Intern;
use App\Models\JobLevel;
use App\Models\JobTitle;
use App\Models\Shift;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Custom actions on the worker resources check the same permissions as their forms: changing workers
 * needs "Update:…" and opening a login account needs "Create:User", whatever else the role may see.
 */
class WorkerActionAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Division $division;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();

        foreach (['Intern', 'Freelancer'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->company = Company::create(['name' => 'PT Franchise', 'code' => 'PFC', 'is_active' => true]);
        $this->division = Division::create(['company_id' => $this->company->id, 'name' => 'JCHICKEN', 'is_active' => true]);
    }

    public function test_employee_bulk_actions_need_update_permission(): void
    {
        $shift = Shift::create(['company_id' => $this->company->id, 'name' => 'Pagi', 'start_time' => '08:00', 'end_time' => '17:00']);
        $employee = $this->employee(['shift_id' => $shift->id, 'has_annual_leave' => true, 'annual_leave_quota' => 5]);

        $this->actingAs($this->account(['ViewAny:Employee', 'View:Employee']));

        // A crafted request mounts and runs the hidden actions directly; with empty data they would clear both.
        Livewire::test(ListEmployees::class)
            ->assertActionHidden(TestAction::make('assignDefaultShift')->table()->bulk())
            ->assertActionHidden(TestAction::make('setAnnualLeave')->table()->bulk())
            ->selectTableRecords([$employee->getKey()])
            ->call('mountAction', 'assignDefaultShift', [], ['table' => true, 'bulk' => true])
            ->call('callMountedAction')
            ->call('mountAction', 'setAnnualLeave', [], ['table' => true, 'bulk' => true])
            ->call('callMountedAction');

        $this->assertSame([$shift->id, true, 5], [$employee->fresh()->shift_id, (bool) $employee->fresh()->has_annual_leave, $employee->fresh()->annual_leave_quota]);

        $this->actingAs($this->account(['ViewAny:Employee', 'View:Employee', 'Update:Employee'], 'HRD Ubah'));

        Livewire::test(ListEmployees::class)
            ->assertActionVisible(TestAction::make('assignDefaultShift')->table()->bulk())
            ->assertActionVisible(TestAction::make('setAnnualLeave')->table()->bulk())
            ->selectTableRecords([$employee->getKey()])
            ->callAction(TestAction::make('assignDefaultShift')->table()->bulk(), data: ['shift_id' => null])
            ->callAction(TestAction::make('setAnnualLeave')->table()->bulk(), data: ['has_annual_leave' => true, 'annual_leave_quota' => 10]);

        $this->assertSame([null, true, 10], [$employee->fresh()->shift_id, (bool) $employee->fresh()->has_annual_leave, $employee->fresh()->annual_leave_quota]);
    }

    public function test_ending_and_reactivating_a_freelancer_need_update_permission(): void
    {
        $active = Freelancer::create(['company_id' => $this->company->id, 'division_id' => $this->division->id, 'full_name' => 'Kru Aktif', 'status' => 'active']);
        $ended = Freelancer::create(['company_id' => $this->company->id, 'division_id' => $this->division->id, 'full_name' => 'Kru Selesai', 'status' => 'completed', 'end_date' => today()->subWeek()]);

        $this->actingAs($this->account(['ViewAny:Freelancer', 'View:Freelancer']));

        Livewire::test(ListFreelancers::class)
            ->assertActionHidden(TestAction::make('endContract')->table($active))
            ->assertActionHidden(TestAction::make('reactivate')->table($ended))
            ->call('mountAction', 'endContract', [], ['table' => true, 'recordKey' => $active->getKey()])
            ->call('callMountedAction')
            ->call('mountAction', 'reactivate', [], ['table' => true, 'recordKey' => $ended->getKey()])
            ->call('callMountedAction');

        $this->assertSame(['active', 'completed'], [$active->fresh()->status, $ended->fresh()->status]);

        $this->actingAs($this->account(['ViewAny:Freelancer', 'View:Freelancer', 'Update:Freelancer'], 'HRD Ubah'));

        Livewire::test(ListFreelancers::class)
            ->assertActionVisible(TestAction::make('endContract')->table($active))
            ->assertActionVisible(TestAction::make('reactivate')->table($ended))
            ->callAction(TestAction::make('endContract')->table($active))
            ->callAction(TestAction::make('reactivate')->table($ended));

        $this->assertSame(['completed', 'active'], [$active->fresh()->status, $ended->fresh()->status]);
    }

    public function test_the_intern_edit_page_opens_an_account_only_with_create_user(): void
    {
        $intern = Intern::create(['company_id' => $this->company->id, 'division_id' => $this->division->id, 'nis' => 'MG-1', 'full_name' => 'Magang', 'institution' => 'SMK', 'phone' => '081211112222', 'status' => 'active']);

        $this->actingAs($this->account(['ViewAny:Intern', 'View:Intern', 'Update:Intern']));

        Livewire::test(EditIntern::class, ['record' => $intern->getRouteKey()])
            ->assertActionHidden('createUser')
            ->call('mountAction', 'createUser')
            ->call('callMountedAction');

        $this->assertNull($intern->fresh()->user_id);

        $this->actingAs($this->account(['ViewAny:Intern', 'View:Intern', 'Update:Intern', 'Create:User'], 'HRD Akun'));

        Livewire::test(EditIntern::class, ['record' => $intern->getRouteKey()])
            ->assertActionVisible('createUser')
            ->callAction('createUser');

        $this->assertTrue($intern->fresh()->user->hasRole('Intern'));
    }

    public function test_creating_a_freelancer_opens_an_account_only_with_create_user(): void
    {
        $form = fn (string $name, string $phone): array => ['full_name' => $name, 'phone' => $phone, 'company_id' => $this->company->id, 'division_id' => $this->division->id, 'status' => 'active'];

        $this->actingAs($this->account(['ViewAny:Freelancer', 'Create:Freelancer']));

        Livewire::test(CreateFreelancer::class)
            ->assertFormFieldHidden('create_account')
            ->fillForm($form('Tanpa Akun', '081233334444'))
            ->set('data.create_account', true)
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertNull(Freelancer::where('full_name', 'Tanpa Akun')->sole()->user_id);

        $this->actingAs($this->account(['ViewAny:Freelancer', 'Create:Freelancer', 'Create:User'], 'HRD Akun'));

        Livewire::test(CreateFreelancer::class)
            ->assertFormFieldVisible('create_account')
            ->assertFormSet(['create_account' => true])
            ->fillForm($form('Dengan Akun', '081255556666'))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(Freelancer::where('full_name', 'Dengan Akun')->sole()->user->hasRole('Freelancer'));
    }

    /**
     * @param  list<string>  $permissions
     */
    private function account(array $permissions, string $roleName = 'HRD Lihat'): User
    {
        $role = Role::findOrCreate($roleName, 'web');
        $role->syncPermissions(array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), $permissions));

        $user = User::factory()->create();
        $user->assignRole($roleName);
        $user->grantDataAccess(DataScope::Companies, companyIds: [$this->company->id]);

        return $user->fresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function employee(array $attributes): Employee
    {
        return Employee::create([
            'company_id' => $this->company->id,
            'division_id' => $this->division->id,
            'job_level_id' => JobLevel::create(['name' => 'Staff', 'level_order' => 1])->id,
            'job_title_id' => JobTitle::create(['name' => 'Kasir'])->id,
            'nip' => 'EMP-1',
            'full_name' => 'Pekerja Satu',
            'status' => 'active',
            ...$attributes,
        ]);
    }
}
