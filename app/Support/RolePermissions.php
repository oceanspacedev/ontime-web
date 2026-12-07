<?php

namespace App\Support;

use App\Enums\SystemRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * What every system role may do by default, as Filament Shield permissions ("Action:Model", pages and
 * widgets "View:Name"). The code checks permissions only; these defaults reproduce what each role could do
 * when access was still decided by role name, and the Roles page changes them from there.
 *
 * Data reach is not here: the Klien boundary and the account's Akses Data decide whose data a permission
 * applies to (see DataAccessService). The Superadmin passes every check through Gate::before.
 */
final class RolePermissions
{
    /** Process any approval stage for workers inside the account's Akses Data (Admin, PIC, Koordinator). */
    public const APPROVE_ANY_STAGE = 'ApproveAnyStage:Approval';

    /** One approval settles every remaining stage (the store coordinator's fast path). */
    public const APPROVE_ALL_STAGES = 'ApproveAllStages:Approval';

    /** Fill in the actual duration of an overtime request. */
    public const FILL_ACTUAL_DURATION = 'FillActualDuration:OvertimeRequest';

    /** Set the Akses Data of an account in Manajemen User. */
    public const MANAGE_ACCESS = 'ManageAccess:User';

    /** "Masuk sebagai": open the panel as another account (see User::canBeImpersonated()). */
    public const IMPERSONATE = 'Impersonate:User';

    /** The CESA food waste report link. */
    public const VIEW_WASTE_REPORT = 'View:WasteReport';

    /** The push about team members who have not checked in yet. */
    public const NOTIFY_TEAM_ATTENDANCE = 'Notify:TeamAttendance';

    /** Hari libur over the master data API. */
    public const VIEW_HOLIDAYS = 'ViewAny:Holiday';

    /** Kebijakan absensi of every company in reach over the master data API. */
    public const VIEW_COMPANY_POLICIES = 'ViewAny:CompanyPolicy';

    /**
     * The approvers list over the master data API. The only Approver name: the panel's ApproverResource is
     * retired, and config/filament-shield.php offers just this box for it.
     */
    public const VIEW_APPROVERS = 'ViewAny:Approver';

    /** Prefix of "Assign:<Role>": which roles an account may hand out. */
    public const ASSIGN_PREFIX = 'Assign:';

    /** CRUD actions given for a resource with full access. */
    private const CRUD = ['ViewAny', 'View', 'Create', 'Update', 'Delete', 'DeleteAny'];

    /** The actions of App\Policies\RolePolicy (resources.manage in config/filament-shield.php). */
    private const ROLE_ACTIONS = ['ViewAny', 'View', 'Create', 'Update', 'Delete'];

    /**
     * Actions the Roles page offered for every resource until nothing was found to check them. Their
     * rows may still exist; see noLongerOffered().
     */
    private const RETIRED_ACTIONS = ['Restore', 'ForceDelete', 'ForceDeleteAny', 'RestoreAny', 'Replicate', 'Reorder'];

    /** Resources whose CRUD names always exist, also before shield:generate ran. */
    private const MODELS = [
        'ApprovalFlow', 'Attendance', 'AttendanceCorrection', 'Company', 'CompanyLocation', 'Division',
        'Employee', 'Freelancer', 'Intern', 'JobLevel', 'JobTitle', 'LeaveRequest', 'OvertimeRequest',
        'Resignation', 'Shift', 'ShiftSchedule', 'ShiftSwapRequest', 'User',
    ];

    private const PAGES_AND_WIDGETS = [
        'View:AbsenHariIni', 'View:ApprovalSaya', 'View:JadwalMingguan', 'View:KalenderCuti', 'View:LaporanAbsensi',
        'View:Panduan', 'View:MekayaChangePassword', 'View:PengaturanSistem', 'View:ApproverPendingWidget', 'View:EmployeeStatsWidget',
        'View:OutletTodayWidget', 'View:PresensiWidget', 'View:SuperadminOverviewWidget', 'View:UserProfileWidget',
    ];

    /**
     * Permissions that are not a resource action, shown in the "Custom" tab of the Roles page.
     *
     * @return array<string, string>
     */
    public static function customPermissions(): array
    {
        $assign = collect(SystemRole::cases())
            ->reject(fn (SystemRole $role): bool => in_array($role, [SystemRole::Superadmin, SystemRole::Pic], true))
            ->mapWithKeys(fn (SystemRole $role): array => [self::assign($role->value) => 'Boleh memberi role '.$role->value])
            ->all();

        return [
            self::APPROVE_ANY_STAGE => 'Memproses tahap persetujuan mana pun (dalam Akses Data)',
            self::APPROVE_ALL_STAGES => 'Satu persetujuan menutup semua tahap',
            self::FILL_ACTUAL_DURATION => 'Mengisi durasi lembur aktual',
            self::MANAGE_ACCESS => 'Mengatur Akses Data akun',
            // No role gets this by default: only the Superadmin, who holds every permission.
            self::IMPERSONATE => 'Masuk sebagai akun lain',
            self::VIEW_WASTE_REPORT => 'Melihat laporan waste',
            self::NOTIFY_TEAM_ATTENDANCE => 'Menerima pengingat tim yang belum absen',
            // Checked by the master data API only; neither has a resource in the panel.
            self::VIEW_HOLIDAYS => 'Melihat hari libur (API)',
            self::VIEW_COMPANY_POLICIES => 'Melihat kebijakan absensi (API)',
            ...$assign,
            // No role gets these by default; they also need the platform owner's reach (see ObservabilityAccess).
            ...ObservabilityAccess::shieldPermissions(),
        ];
    }

    public static function assign(string $roleName): string
    {
        return self::ASSIGN_PREFIX.$roleName;
    }

    /**
     * Permissions that only this application hands out: Core SSO neither receives their names nor may
     * grant or revoke them (observability, impersonation, roles, role assignment, Akses Data, Klien).
     */
    public static function managedLocallyOnly(string $name): bool
    {
        return array_key_exists($name, ObservabilityAccess::shieldPermissions())
            || in_array($name, [self::IMPERSONATE, self::MANAGE_ACCESS], true)
            || str_starts_with($name, self::ASSIGN_PREFIX)
            || str_ends_with($name, ':Role')
            || str_ends_with($name, ':Tenant');
    }

    /**
     * The catalog shared with Core SSO: the names core:sync-permissions sends and the only ones Core may
     * grant at sign-in. Any other name is dropped, so Core cannot create a permission named after a policy
     * ability or gate ("update", "viewHorizon"), which Spatie would grant before the policy is asked.
     *
     * @return list<string>
     */
    public static function sharedWithCore(): array
    {
        return array_values(array_filter(
            self::all(),
            fn (string $name): bool => ! self::managedLocallyOnly($name),
        ));
    }

    /**
     * Names the Roles page offered before and no longer does, because no code checks them: the retired
     * actions of every resource, every "…:Tenant", and the CRUD names of Role and Approver that are not
     * in all() ("DeleteAny:Role", every Approver name but VIEW_APPROVERS). Their rows are not deleted by a
     * deploy (permissions:prune-stale lists them), so until then they are neither sent to Core nor taken
     * from it.
     */
    public static function noLongerOffered(string $name): bool
    {
        if (in_array($name, self::all(), true) || ! str_contains($name, ':')) {
            return false;
        }

        [$action, $subject] = explode(':', $name, 2);

        return in_array($action, self::RETIRED_ACTIONS, true)
            || $subject === 'Tenant'
            || (in_array($subject, ['Approver', 'Role'], true) && in_array($action, self::CRUD, true));
    }

    /**
     * Default permissions per system role. The Superadmin gets every permission.
     *
     * @return array<string, list<string>>
     */
    public static function defaults(): array
    {
        // Pages, widgets and own requests: anyone signed in (a worker profile is still required where it applies).
        $everyone = [
            'View:AbsenHariIni', 'View:PresensiWidget', 'View:UserProfileWidget', 'View:EmployeeStatsWidget',
            'View:Panduan', 'View:MekayaChangePassword',
            'Create:LeaveRequest', 'Create:OvertimeRequest', 'Create:AttendanceCorrection',
        ];

        // Lists and reports that the store coordinator does not get.
        $requestLists = [
            'View:LaporanAbsensi',
            ...self::actions(['LeaveRequest', 'OvertimeRequest', 'AttendanceCorrection'], ['ViewAny', 'View']),
        ];

        $approvalInbox = ['View:ApprovalSaya', 'View:ApproverPendingWidget', ...self::actions(['ShiftSwapRequest'], ['ViewAny', 'View'])];
        $manageRequests = self::actions(['LeaveRequest', 'OvertimeRequest', 'AttendanceCorrection'], ['Update', 'Delete', 'DeleteAny']);
        $baseRoles = [SystemRole::Bod, SystemRole::Approver, SystemRole::Employee, SystemRole::Intern, SystemRole::Freelancer];
        $assignBase = array_map(fn (SystemRole $role): string => self::assign($role->value), $baseRoles);

        $admin = [
            ...$everyone, ...$requestLists, ...$approvalInbox, ...$manageRequests,
            'View:KalenderCuti', 'View:JadwalMingguan', 'View:OutletTodayWidget',
            ...self::actions(['Resignation', 'Attendance', 'Employee', 'Intern', 'Freelancer', 'Shift', 'ShiftSchedule', 'ApprovalFlow', 'Division', 'CompanyLocation'], self::CRUD),
            ...self::actions(['Company'], ['ViewAny', 'View', 'Update']),
            ...self::actions(['JobLevel', 'JobTitle'], ['ViewAny', 'View']),
            ...self::actions(['User'], ['ViewAny', 'View', 'Create', 'Update', 'Delete']),
            self::APPROVE_ANY_STAGE, self::FILL_ACTUAL_DURATION, self::MANAGE_ACCESS,
            self::assign(SystemRole::Koordinator->value), ...$assignBase,
        ];

        $coordinator = [
            ...$everyone, ...$approvalInbox, ...$manageRequests,
            // Kalender Cuti: the app always opened it for coordinators; the panel menu now shows it too.
            'View:JadwalMingguan', 'View:OutletTodayWidget', 'View:KalenderCuti',
            ...self::actions(['Resignation'], ['Create', 'Update', 'Delete', 'DeleteAny']),
            ...self::actions(['Attendance', 'Freelancer', 'Shift', 'ShiftSchedule'], self::CRUD),
            self::APPROVE_ANY_STAGE, self::APPROVE_ALL_STAGES, self::FILL_ACTUAL_DURATION,
            self::VIEW_WASTE_REPORT, self::NOTIFY_TEAM_ATTENDANCE,
            // "Buat Akun" for their crew in Freelance; Manajemen User stays closed without ViewAny:User.
            'Create:User', ...$assignBase,
        ];

        $approver = [
            ...$everyone, ...$requestLists, ...$approvalInbox,
            'View:KalenderCuti', self::FILL_ACTUAL_DURATION,
            ...self::actions(['Resignation'], ['ViewAny', 'View', 'Create']),
        ];

        $worker = [...$everyone, ...$requestLists];

        return array_map(fn (array $permissions): array => array_values(array_unique($permissions)), [
            SystemRole::Admin->value => $admin,
            // A PIC account is always also an Admin: the PIC role only adds what the owner of a Klien does.
            SystemRole::Pic->value => [
                ...self::actions(['Company'], ['Create', 'Delete', 'DeleteAny']),
                'DeleteAny:User',
                self::assign(SystemRole::Admin->value),
            ],
            SystemRole::Koordinator->value => $coordinator,
            SystemRole::Bod->value => $approver,
            SystemRole::Approver->value => $approver,
            SystemRole::Employee->value => [...$worker, 'View:KalenderCuti', ...self::actions(['Resignation'], ['ViewAny', 'View', 'Create'])],
            SystemRole::Intern->value => $worker,
            SystemRole::Freelancer->value => [...$worker, 'View:KalenderCuti'],
        ]);
    }

    /**
     * Every permission name the application knows. Each must exist as a row even where shield:generate
     * never ran (production only runs migrations): the CRUD names of MODELS, the Role actions, the
     * approvers list, pages and widgets, the custom permissions and every role default.
     * ensurePermissionsExist() creates them, so they can be granted and held by the Superadmin role. The
     * Roles page does not read this list: it offers Shield's own catalog, and ShieldPermissionCatalogTest
     * keeps the two equal, name for name.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return array_values(array_unique([
            ...self::actions(self::MODELS, self::CRUD),
            ...self::actions(['Role'], self::ROLE_ACTIONS),
            self::VIEW_APPROVERS,
            ...self::PAGES_AND_WIDGETS,
            ...array_keys(self::customPermissions()),
            ...array_merge(...array_values(self::defaults())),
        ]));
    }

    /**
     * Create the permission names that do not exist yet, in one insert.
     *
     * @return int how many were created
     */
    public static function ensurePermissionsExist(string $guard = 'web'): int
    {
        $table = config('permission.table_names.permissions');
        $existing = DB::table($table)->where('guard_name', $guard)->pluck('name')->all();
        $missing = array_values(array_diff(self::all(), $existing));

        if ($missing !== []) {
            $now = now();
            DB::table($table)->insert(array_map(fn (string $name): array => [
                'name' => $name, 'guard_name' => $guard, 'created_at' => $now, 'updated_at' => $now,
            ], $missing));

            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        return count($missing);
    }

    /**
     * Give a system role its defaults. $keepExisting keeps what was ticked on the Roles page; without it
     * the role gets exactly the defaults. Other roles are left alone.
     */
    public static function syncDefaults(Role $role, bool $keepExisting = true): void
    {
        if ($role->name === User::superAdminRoleName()) {
            self::ensurePermissionsExist($role->guard_name);
            $ids = Permission::query()->where('guard_name', $role->guard_name)->pluck('id')->all();
        } else {
            $names = self::defaults()[$role->name] ?? null;

            if ($names === null) {
                return;
            }

            self::ensurePermissionsExist($role->guard_name);
            $ids = Permission::query()->where('guard_name', $role->guard_name)->whereIn('name', $names)->pluck('id')->all();
        }

        $keepExisting ? $role->permissions()->syncWithoutDetaching($ids) : $role->permissions()->sync($ids);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @param  list<string>  $models
     * @param  list<string>  $actions
     * @return list<string>
     */
    private static function actions(array $models, array $actions): array
    {
        $names = [];

        foreach ($models as $model) {
            foreach ($actions as $action) {
                $names[] = "{$action}:{$model}";
            }
        }

        return $names;
    }
}
