<?php

namespace Tests\Feature;

use App\Enums\AttendanceStatus;
use App\Enums\DataScope;
use App\Filament\Resources\LeaveRequests\Pages\CreateLeaveRequest;
use App\Filament\Resources\LeaveRequests\Pages\EditLeaveRequest;
use App\Filament\Resources\LeaveRequests\Pages\ListLeaveRequests;
use App\Models\ApprovalFlow;
use App\Models\Attendance;
use App\Models\Company;
use App\Models\CompanyLocation;
use App\Models\Division;
use App\Models\Employee;
use App\Models\JobLevel;
use App\Models\JobTitle;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\Shift;
use App\Models\ShiftSchedule;
use App\Models\ShiftScheduleChange;
use App\Models\User;
use App\Services\AnnualLeaveService;
use App\Services\ApprovalFlowService;
use App\Services\ShiftAssignmentService;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DayOffLeaveRequestTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Division $division;

    private CompanyLocation $outlet;

    private Shift $morning;

    private User $admin;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-17 09:00'));

        foreach (['Superadmin', 'Admin', 'Approver', 'Employee'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->company = Company::create(['name' => 'PT Franchise', 'code' => 'PFC', 'is_active' => true]);
        $this->company->policy()->update(['uses_shift_roster' => true]);
        $this->division = Division::create(['company_id' => $this->company->id, 'name' => 'LUUCA', 'is_active' => true]);
        $this->outlet = CompanyLocation::create(['company_id' => $this->company->id, 'division_id' => $this->division->id, 'name' => 'Luuca Ciledug', 'latitude' => -6.2, 'longitude' => 106.7]);
        $this->morning = Shift::create(['company_id' => $this->company->id, 'name' => 'Pagi', 'code' => 'P', 'start_time' => '08:00', 'end_time' => '17:00']);
        $this->approvalStage(1);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('Admin');
        $this->admin->grantDataAccess(DataScope::All);
        $this->superadmin = User::factory()->create(['is_active' => true]);
        $this->superadmin->assignRole('Superadmin');
    }

    public function test_only_the_final_approval_makes_the_dates_days_off_and_the_reports_count_them_as_off(): void
    {
        $this->approvalStage(2);
        $employee = $this->employee();
        $schedules = $this->rosterWeek($employee, '2026-11-09', dayOff: ['2026-11-11']);
        Sanctum::actingAs($employee->user);

        $id = $this->postJson('/api/v1/leave-requests', $this->payload('2026-11-11', '2026-11-13'))
            ->assertCreated()
            ->assertJsonPath('message', 'Pengajuan Libur berhasil dibuat')
            ->assertJsonPath('data.leave_type', LeaveRequest::TYPE_DAY_OFF)
            ->assertJsonPath('data.leave_type_label', 'Libur')
            ->assertJsonPath('data.days_count', 2)
            ->json('data.id');

        $this->assertReported(absent: 6, off: 1);

        $leave = $this->approve(LeaveRequest::findOrFail($id));

        $this->assertSame(['pending', 2], [$leave->status, $leave->current_step]);
        $this->assertFalse($schedules['2026-11-12']->fresh()->is_day_off, 'The first stage leaves the roster alone.');
        $this->assertSame(0, ShiftScheduleChange::where('source', ShiftScheduleChange::SOURCE_DAY_OFF_REQUEST)->count());

        $leave = $this->approve($leave);

        $this->assertSame(['approved', 2, []], [$leave->status, $leave->days_count, $leave->charged_dates]);

        foreach (['2026-11-12', '2026-11-13'] as $date) {
            $row = ShiftSchedule::where('employee_id', $employee->id)->whereDate('date', $date)->sole();
            $this->assertSame([$schedules[$date]->id, true, null, null], [$row->id, $row->is_day_off, $row->shift_id, $row->company_location_id]);
        }

        $changes = ShiftScheduleChange::where('source', ShiftScheduleChange::SOURCE_DAY_OFF_REQUEST)->orderBy('date')->get();
        $this->assertSame(['2026-11-12', '2026-11-13'], $changes->map(fn (ShiftScheduleChange $change): string => $change->date->toDateString())->all());
        $this->assertSame([[ShiftScheduleChange::ACTION_UPDATED, "Pengajuan Libur #{$id}", $this->superadmin->id]], $changes->map(fn (ShiftScheduleChange $change): array => [$change->action, $change->reason, $change->changed_by])->unique()->values()->all());

        $this->assertSame(0, Attendance::where('employee_id', $employee->id)->count());
        $this->assertSame(['annual_leave_quota' => 12, 'used_days' => 0, 'remaining_days' => 12], array_intersect_key(app(AnnualLeaveService::class)->summary($employee), array_flip(['annual_leave_quota', 'used_days', 'remaining_days'])));
        $this->assertReported(absent: 4, off: 3);
    }

    public function test_a_worker_on_fixed_hours_gets_the_day_off_and_stays_on_fixed_hours(): void
    {
        $this->company->policy()->update(['uses_shift_roster' => false]);
        $employee = $this->employee();

        $this->assertReported(absent: 11, off: 0);

        $this->approve($this->pendingDayOff($employee, '2026-11-12', '2026-11-12'));

        $row = ShiftSchedule::where('employee_id', $employee->id)->sole();
        $this->assertSame(['2026-11-12', true, $this->superadmin->id], [$row->date->toDateString(), $row->is_day_off, $row->created_by]);
        $change = ShiftScheduleChange::query()->sole();
        $this->assertSame([ShiftScheduleChange::ACTION_CREATED, ShiftScheduleChange::SOURCE_DAY_OFF_REQUEST], [$change->action, $change->source]);

        $this->assertReported(absent: 10, off: 1);
    }

    public function test_filing_is_refused_for_a_date_that_cannot_become_a_day_off(): void
    {
        $employee = $this->employee();
        $this->rosterWeek($employee, '2026-11-09', dayOff: ['2026-11-15']);
        Sanctum::actingAs($employee->user);

        Attendance::create(['employee_id' => $employee->id, 'date' => '2026-11-10', 'check_in' => '2026-11-10 08:00:00', 'status' => AttendanceStatus::PendingApproval]);
        $evening = Shift::create(['company_id' => $this->company->id, 'name' => 'Malam', 'code' => 'M', 'start_time' => '18:00', 'end_time' => '22:00']);
        ShiftSchedule::create(['employee_id' => $employee->id, 'date' => '2026-11-11', 'sequence' => 2, 'shift_id' => $evening->id, 'company_location_id' => $this->outlet->id]);
        OvertimeRequest::create(['employee_id' => $employee->id, 'date' => '2026-11-12', 'start_time' => '17:00', 'end_time' => '19:00', 'duration_minutes' => 120, 'reason' => 'Stok opname', 'status' => 'pending']);
        LeaveRequest::create(['employee_id' => $employee->id, 'leave_type' => 'permission', 'start_date' => '2026-11-13', 'end_date' => '2026-11-13', 'days_count' => 1, 'reason' => 'Urusan keluarga', 'status' => 'pending']);

        $refusals = [
            '2026-11-10' => ['leave_type', 'Sudah ada presensi pada tanggal 10/11/2026. Pilih tanggal lain.'],
            '2026-11-11' => ['leave_type', 'Tanggal 11/11/2026 punya lebih dari satu jadwal. Pilih tanggal lain.'],
            '2026-11-12' => ['leave_type', 'Sudah ada pengajuan lembur pada tanggal 12/11/2026. Pilih tanggal lain.'],
            '2026-11-13' => ['leave_type', 'Tanggal cuti bertabrakan dengan pengajuan Izin Anda pada 13/11/2026. Pilih tanggal lain.'],
            '2026-11-15' => ['start_date', AnnualLeaveService::NO_WORKDAY_MESSAGE.'.'],
        ];

        foreach ($refusals as $date => [$field, $message]) {
            $this->postJson('/api/v1/leave-requests', $this->payload($date, $date))
                ->assertUnprocessable()
                ->assertJsonPath("errors.{$field}.0", $message);
        }

        $this->assertSame(1, LeaveRequest::count());
    }

    public function test_libur_skips_existing_days_off_even_when_other_leave_counts_calendar_days(): void
    {
        $this->company->policy()->update(['uses_shift_roster' => false]);
        $employee = $this->employee();
        $this->rosterWeek($employee, '2026-11-23', dayOff: ['2026-11-24']);
        Sanctum::actingAs($employee->user);

        $this->postJson('/api/v1/leave-requests', $this->payload('2026-11-24', '2026-11-24'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('start_date');
        $id = $this->postJson('/api/v1/leave-requests', $this->payload('2026-11-23', '2026-11-24'))
            ->assertCreated()
            ->assertJsonPath('data.days_count', 1)
            ->json('data.id');

        $this->putJson("/api/v1/leave-requests/{$id}", ['leave_type' => 'permission'])
            ->assertOk()->assertJsonPath('data.days_count', 2);
        $this->putJson("/api/v1/leave-requests/{$id}", ['leave_type' => 'day_off'])
            ->assertOk()->assertJsonPath('data.days_count', 1);

        $this->assertSame(1, $this->approve(LeaveRequest::findOrFail($id))->days_count);
        $this->assertSame(1, ShiftScheduleChange::where('source', ShiftScheduleChange::SOURCE_DAY_OFF_REQUEST)->count());
    }

    public function test_libur_can_replace_a_scheduled_weekend_shift(): void
    {
        $this->company->policy()->update(['uses_shift_roster' => false]);
        $employee = $this->employee();
        $saturday = $this->schedule($employee, '2026-11-21');
        Sanctum::actingAs($employee->user);

        $id = $this->postJson('/api/v1/leave-requests', $this->payload('2026-11-21', '2026-11-21'))
            ->assertCreated()
            ->json('data.id');
        $this->approve(LeaveRequest::findOrFail($id));

        $this->assertTrue($saturday->refresh()->is_day_off);
    }

    public function test_a_clash_that_appears_before_the_final_approval_refuses_it_and_leaves_everything_as_it_was(): void
    {
        $evening = Shift::create(['company_id' => $this->company->id, 'name' => 'Malam', 'code' => 'M', 'start_time' => '18:00', 'end_time' => '22:00']);

        $clashes = [
            'sudah melakukan presensi pada tanggal 13/11/2026' => fn (Employee $employee) => Attendance::create(['employee_id' => $employee->id, 'date' => '2026-11-13', 'check_in' => '2026-11-13 08:00:00', 'status' => AttendanceStatus::PendingApproval]),
            'lembur pada tanggal 13/11/2026' => fn (Employee $employee) => OvertimeRequest::create(['employee_id' => $employee->id, 'date' => '2026-11-13', 'start_time' => '17:00', 'end_time' => '19:00', 'duration_minutes' => 120, 'reason' => 'Stok opname', 'status' => 'pending']),
            'sudah memiliki lembur yang disetujui pada tanggal 13/11/2026' => fn (Employee $employee) => OvertimeRequest::create(['employee_id' => $employee->id, 'date' => '2026-11-13', 'start_time' => '17:00', 'end_time' => '19:00', 'duration_minutes' => 120, 'reason' => 'Stok opname', 'status' => 'approved']),
            'Tanggal 13/11/2026 punya lebih dari satu jadwal' => fn (Employee $employee) => ShiftSchedule::create(['employee_id' => $employee->id, 'date' => '2026-11-13', 'sequence' => 2, 'shift_id' => $evening->id, 'company_location_id' => $this->outlet->id]),
            'yang bertabrakan dengan Libur ini' => fn (Employee $employee) => LeaveRequest::create(['employee_id' => $employee->id, 'leave_type' => 'sick', 'start_date' => '2026-11-13', 'end_date' => '2026-11-14', 'days_count' => 2, 'charged_dates' => ['2026-11-13', '2026-11-14'], 'reason' => 'Demam', 'status' => 'approved']),
        ];

        foreach ($clashes as $expected => $arrange) {
            $employee = $this->employee();
            $schedules = $this->rosterWeek($employee, '2026-11-09');
            $leave = $this->pendingDayOff($employee, '2026-11-12', '2026-11-13');
            $arrange($employee);

            try {
                $this->approve($leave);
                $this->fail("The approval should be refused: {$expected}.");
            } catch (ValidationException $exception) {
                $this->assertStringContainsString($expected, $exception->errors()['approve'][0]);
            }

            $leave->refresh();
            $this->assertSame(['pending', 2, null], [$leave->status, $leave->days_count, $leave->charged_dates]);
            $this->assertSame([false, false], [$schedules['2026-11-12']->fresh()->is_day_off, $schedules['2026-11-13']->fresh()->is_day_off], 'No date is made a day off when one of them clashes.');
            $this->assertSame(0, ShiftScheduleChange::where('employee_id', $employee->id)->where('source', ShiftScheduleChange::SOURCE_DAY_OFF_REQUEST)->count());
            $this->assertSame(0, Attendance::where('employee_id', $employee->id)->where('status', AttendanceStatus::Leave->value)->count());
        }
    }

    public function test_an_approver_without_roster_access_makes_the_day_off_by_approving(): void
    {
        $approver = User::factory()->create(['is_active' => true]);
        ApprovalFlow::query()->delete();
        ApprovalFlow::create(['company_id' => $this->company->id, 'request_type' => 'leave', 'step_number' => 1, 'step_order' => 1, 'name' => 'Atasan', 'approver_type' => 'user', 'user_id' => $approver->id]);
        $employee = $this->employee();
        $schedule = $this->schedule($employee, '2026-11-24');
        $leave = $this->pendingDayOff($employee, '2026-11-24', '2026-11-24');
        Sanctum::actingAs($approver);

        try {
            app(ShiftAssignmentService::class)->assignDay($approver, $employee, '2026-11-24', ShiftAssignmentService::MODE_DAY_OFF);
            $this->fail('The approver has no roster access of their own.');
        } catch (AuthorizationException) {
            $this->assertFalse($schedule->fresh()->is_day_off);
        }

        $this->putJson("/api/v1/approvals/leave/{$leave->id}/process", ['action' => 'approved'])->assertOk();

        $this->assertSame('approved', $leave->fresh()->status);
        $this->assertTrue($schedule->fresh()->is_day_off);
        $this->assertSame($approver->id, ShiftScheduleChange::where('source', ShiftScheduleChange::SOURCE_DAY_OFF_REQUEST)->sole()->changed_by);
    }

    public function test_a_pending_permission_cannot_replace_an_approved_libur_on_fixed_hours(): void
    {
        $this->company->policy()->update(['uses_shift_roster' => false]);
        $employee = $this->employee();
        $dayOff = $this->pendingDayOff($employee, '2026-11-24', '2026-11-24');
        $permission = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type' => 'permission',
            'start_date' => '2026-11-24',
            'end_date' => '2026-11-24',
            'days_count' => 1,
            'reason' => 'Keperluan keluarga',
            'status' => 'pending',
        ]);
        app(ApprovalFlowService::class)->generateSteps($permission, 'leave');
        $this->approve($dayOff);

        $this->assertThrows(fn () => $this->approve($permission->fresh()), ValidationException::class);

        $this->assertSame('pending', $permission->fresh()->status);
        $this->assertTrue(ShiftSchedule::where('employee_id', $employee->id)->sole()->is_day_off);
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_a_processed_libur_keeps_its_type_and_dates_and_no_processed_leave_becomes_one(): void
    {
        $employee = $this->employee();
        $schedules = $this->rosterWeek($employee, '2026-11-23');
        $libur = $this->approve($this->pendingDayOff($employee, '2026-11-24', '2026-11-24'));
        $permission = LeaveRequest::create(['employee_id' => $employee->id, 'leave_type' => 'permission', 'start_date' => '2026-11-26', 'end_date' => '2026-11-26', 'days_count' => 1, 'reason' => 'Urusan keluarga', 'status' => 'pending']);
        app(ApprovalFlowService::class)->generateSteps($permission, 'leave');
        $permission = $this->approve($permission->fresh());
        $this->actingAs($this->superadmin);

        $attempts = [
            [$libur, ['start_date' => '2026-11-25', 'end_date' => '2026-11-25']],
            [$libur, ['leave_type' => 'permission']],
            [$permission, ['leave_type' => LeaveRequest::TYPE_DAY_OFF]],
        ];

        foreach ($attempts as [$record, $change]) {
            Livewire::test(EditLeaveRequest::class, ['record' => $record->getKey()])
                ->fillForm($change)
                ->call('save')
                ->assertHasFormErrors(['leave_type'])
                ->assertSee(LeaveRequest::DAY_OFF_CHANGE_MESSAGE);
        }

        $this->assertSame([LeaveRequest::TYPE_DAY_OFF, '2026-11-24', []], [$libur->fresh()->leave_type, $libur->fresh()->start_date->toDateString(), $libur->fresh()->charged_dates]);
        $this->assertSame(['permission', ['2026-11-26']], [$permission->fresh()->leave_type, $permission->fresh()->charged_dates]);
        $this->assertFalse($schedules['2026-11-25']->fresh()->is_day_off);
        $this->assertFalse($schedules['2026-11-26']->fresh()->is_day_off);
        $this->assertSame(1, Attendance::where('employee_id', $employee->id)->whereDate('date', '2026-11-26')->where('status', AttendanceStatus::Leave->value)->count());

        Livewire::test(EditLeaveRequest::class, ['record' => $libur->getKey()])
            ->fillForm(['reason' => 'Acara keluarga besar'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('Acara keluarga besar', $libur->fresh()->reason);

        Livewire::test(EditLeaveRequest::class, ['record' => $libur->getKey()])->assertActionHidden(DeleteAction::class);
        $this->assertModelExists($libur);
        $this->assertTrue($schedules['2026-11-24']->fresh()->is_day_off);
    }

    public function test_a_page_opened_before_approval_cannot_move_or_delete_the_approved_day_off(): void
    {
        $employee = $this->employee();
        $schedules = $this->rosterWeek($employee, '2026-11-23');
        $pending = $this->pendingDayOff($employee, '2026-11-24', '2026-11-24');
        $this->actingAs($this->superadmin);
        $page = Livewire::test(EditLeaveRequest::class, ['record' => $pending->id]);
        $this->approve($pending->fresh());

        $page->fillForm(['start_date' => '2026-11-25', 'end_date' => '2026-11-25'])
            ->call('save')
            ->assertHasFormErrors(['leave_type']);
        $this->assertThrows(fn () => $pending->delete(), ValidationException::class);

        $this->assertSame('approved', $pending->fresh()->status);
        $this->assertTrue($schedules['2026-11-24']->fresh()->is_day_off);
        $this->assertFalse($schedules['2026-11-25']->fresh()->is_day_off);
    }

    public function test_bulk_delete_skips_approved_libur_and_removes_the_pending_request(): void
    {
        $employee = $this->employee();
        $this->rosterWeek($employee, '2026-11-23');
        $pending = $this->pendingDayOff($employee, '2026-11-25', '2026-11-25');
        $approved = $this->approve($this->pendingDayOff($employee, '2026-11-24', '2026-11-24'));

        Livewire::test(ListLeaveRequests::class)
            ->selectTableRecords([$pending->getKey(), $approved->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk());

        $this->assertModelExists($approved);
        $this->assertModelMissing($pending);
    }

    public function test_a_worker_cannot_move_a_libur_once_an_approver_acted(): void
    {
        $this->approvalStage(2);
        $employee = $this->employee();
        $schedules = $this->rosterWeek($employee, '2026-11-23');
        $leave = $this->approve($this->pendingDayOff($employee, '2026-11-24', '2026-11-24'));
        Sanctum::actingAs($employee->user);

        $this->putJson("/api/v1/leave-requests/{$leave->id}", ['start_date' => '2026-11-25', 'end_date' => '2026-11-25'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.leave_type.0', LeaveRequest::DAY_OFF_CHANGE_MESSAGE);

        $this->approve($leave->fresh());

        $this->assertTrue($schedules['2026-11-24']->fresh()->is_day_off);
        $this->assertFalse($schedules['2026-11-25']->fresh()->is_day_off);
    }

    public function test_a_shift_planned_on_an_approved_libur_afterwards_is_not_shown_as_leave(): void
    {
        $employee = $this->employee();
        $this->schedule($employee, '2026-11-17');
        $this->approve($this->pendingDayOff($employee, '2026-11-17', '2026-11-17'));
        Sanctum::actingAs($employee->user);
        $this->getJson('/api/v1/attendance/today')
            ->assertOk()
            ->assertJsonPath('is_on_leave', false)
            ->assertJsonPath('schedule.is_day_off', true)
            ->assertJsonPath('schedules.0.state', 'libur');

        Sanctum::actingAs($this->admin);

        $this->assertSame('libur', $this->rosterStateToday($employee));

        app(ShiftAssignmentService::class)->assignDay($this->admin, $employee, '2026-11-17', ShiftAssignmentService::MODE_SHIFT, $this->morning->id, $this->outlet->id, source: 'panel');

        $this->assertSame('belum', $this->rosterStateToday($employee));
    }

    public function test_the_panel_form_offers_libur_with_its_hint(): void
    {
        $employee = $this->employee();
        $this->schedule($employee, '2026-11-24');
        $this->actingAs($employee->user);

        Livewire::test(CreateLeaveRequest::class)
            ->assertDontSee(LeaveRequest::DAY_OFF_HINT)
            ->fillForm(['leave_type' => LeaveRequest::TYPE_DAY_OFF, 'start_date' => '2026-11-24', 'end_date' => '2026-11-24', 'reason' => 'Acara keluarga'])
            ->assertSee(LeaveRequest::DAY_OFF_HINT)
            ->call('create')
            ->assertHasNoFormErrors();

        $leave = LeaveRequest::query()->sole();
        $this->assertSame([LeaveRequest::TYPE_DAY_OFF, 'pending', 1], [$leave->leave_type, $leave->status, $leave->days_count]);
        $this->assertSame(1, $leave->approvalSteps()->count());
    }

    private function assertReported(int $absent, int $off, int $leave = 0): void
    {
        Sanctum::actingAs($this->admin);

        $total = $this->getJson('/api/v1/team/recap?month=2026-11')->assertOk()->json('total');
        $this->assertSame(['absent' => $absent, 'off' => $off, 'leave' => $leave], ['absent' => (int) $total['absent_days'], 'off' => (int) $total['off_days'], 'leave' => (int) $total['leave_days']]);

        $summary = $this->getJson('/api/v1/laporan-absensi?start_date=2026-11-01&end_date=2026-11-30')->assertOk()->json('summary');
        $this->assertSame(['absent' => $absent, 'off' => $off, 'leave' => $leave], ['absent' => $summary['total_absent'], 'off' => $summary['total_off'], 'leave' => $summary['total_leave']]);
    }

    private function rosterStateToday(Employee $employee): ?string
    {
        return collect($this->getJson('/api/v1/team/roster')->assertOk()->json('outlets'))
            ->flatMap(fn (array $outlet): array => $outlet['entries'])
            ->firstWhere('worker.name', $employee->full_name)['state'] ?? null;
    }

    private function approvalStage(int $order): void
    {
        ApprovalFlow::create(['company_id' => $this->company->id, 'request_type' => 'leave', 'step_number' => $order, 'step_order' => $order, 'name' => "Tahap {$order}", 'approver_type' => 'role', 'approver_role' => 'Approver']);
    }

    /**
     * @param  list<string>  $dayOff
     * @return array<string, ShiftSchedule>
     */
    private function rosterWeek(Employee $employee, string $monday, array $dayOff = []): array
    {
        $schedules = [];

        for ($offset = 0; $offset < 7; $offset++) {
            $date = Carbon::parse($monday)->addDays($offset)->toDateString();
            $schedules[$date] = in_array($date, $dayOff, true)
                ? ShiftSchedule::create(['employee_id' => $employee->id, 'date' => $date, 'is_day_off' => true])
                : $this->schedule($employee, $date);
        }

        return $schedules;
    }

    private function schedule(Employee $employee, string $date): ShiftSchedule
    {
        return ShiftSchedule::create(['employee_id' => $employee->id, 'date' => $date, 'shift_id' => $this->morning->id, 'company_location_id' => $this->outlet->id]);
    }

    private function employee(): Employee
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('Employee');

        return Employee::create([
            'user_id' => $user->id,
            'company_id' => $this->company->id,
            'division_id' => $this->division->id,
            'job_level_id' => JobLevel::firstOrCreate(['name' => 'Staff'], ['level_order' => 1])->id,
            'job_title_id' => JobTitle::firstOrCreate(['name' => 'Staff'])->id,
            'nip' => 'PFC-'.$user->id,
            'full_name' => "Pekerja {$user->id}",
            'join_date' => '2024-01-02',
            'status' => 'active',
            'has_annual_leave' => true,
            'annual_leave_quota' => 12,
        ])->load('user');
    }

    /**
     * @return array<string, string>
     */
    private function payload(string $start, string $end): array
    {
        return ['leave_type' => LeaveRequest::TYPE_DAY_OFF, 'start_date' => $start, 'end_date' => $end, 'reason' => 'Acara keluarga'];
    }

    private function pendingDayOff(Employee $employee, string $start, string $end): LeaveRequest
    {
        $leave = LeaveRequest::create([
            'employee_id' => $employee->id,
            'days_count' => count(app(AnnualLeaveService::class)->chargedDates($employee, Carbon::parse($start), Carbon::parse($end))),
            'status' => 'pending',
        ] + $this->payload($start, $end));

        app(ApprovalFlowService::class)->generateSteps($leave, 'leave');

        return $leave->fresh();
    }

    private function approve(LeaveRequest $leave): LeaveRequest
    {
        $this->actingAs($this->superadmin);

        app(ApprovalFlowService::class)->approveStep($leave, $this->superadmin);

        return $leave->fresh();
    }
}
