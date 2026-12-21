import type { Company, LeaveType, User } from './api/types';

export interface LeaveTypeOption {
  value: LeaveType;
  label: string;
  hint?: string;
}

const ALL_LEAVE_TYPES: LeaveTypeOption[] = [
  { value: 'annual_leave', label: 'Cuti Tahunan' },
  { value: 'permission', label: 'Izin' },
  { value: 'sick', label: 'Sakit' },
  { value: 'maternity', label: 'Cuti Melahirkan' },
  { value: 'unpaid', label: 'Cuti Tanpa Gaji' },
  { value: 'day_off', label: 'Libur', hint: 'Setelah persetujuan terakhir, jadwal berubah menjadi OFF tanpa mengurangi kuota cuti tahunan.' },
];

export type ProfileKind = 'employee' | 'intern' | 'freelancer';

export interface Access {
  roles: string[];
  hasRole: (role: string) => boolean;
  hasPermission: (permission: string) => boolean;
  /** The worker profile linked to the account, if any. */
  profileKind: ProfileKind | null;
  profileName: string;
  company: Company | null;
  /** Presensi and requests need a worker profile. */
  canUseAttendance: boolean;
  canRequestLeave: boolean;
  canRequestOvertime: boolean;
  canRequestCorrection: boolean;
  canResign: boolean;
  canSeeLeaveCalendar: boolean;
  canApprove: boolean;
  /** Runs a team from the Tim tab: roster per outlet, schedules and freelancers. */
  canManageTeam: boolean;
  /** A Koordinator of franchise outlets. */
  isCoordinator: boolean;
  /** Link to the CESA waste report when the server offers it to this user. */
  wasteUrl: string | null;
  isSuperadmin: boolean;
  /** The PIC of a Klien: full responsibility for its companies, policies and accounts. */
  isPic: boolean;
  /** Kelola Klien: attendance policy, locations, companies and divisions. */
  canManageCompanies: boolean;
  /** Kelola Klien: Akun & akses. */
  canManageAccounts: boolean;
  /** HR gave this employee annual leave; never true for interns and freelancers. */
  hasAnnualLeave: boolean;
  leaveTypes: LeaveTypeOption[];
  masterFacePhoto: string | null;
  masterFaceVerifiedAt: string | null;
}

/**
 * Mirrors section 4.1 of API.md: a worker profile unlocks presensi and requests, and the permissions the
 * server checks decide each menu. A server that sends no `permissions` list falls back to the roles.
 */
export function deriveAccess(user: User | null): Access {
  const roles = user?.roles ?? [];
  const hasServerPermissions = Array.isArray(user?.permissions);
  const permissions = new Set(user?.permissions ?? []);
  const hasRole = (role: string) => roles.includes(role);
  const hasPermission = (permission: string) => permissions.has(permission);

  const isSuperadmin = hasRole('Superadmin');
  const isWorkerRole = hasRole('Employee') || hasRole('Intern') || hasRole('Freelancer');
  const isApproverRole = hasRole('Approver') || hasRole('BOD') || hasRole('Admin') || hasRole('Koordinator') || isSuperadmin;

  const profile = user?.employee ?? user?.intern ?? user?.freelancer ?? null;
  const profileKind: ProfileKind | null = user?.employee ? 'employee' : user?.intern ? 'intern' : user?.freelancer ? 'freelancer' : null;
  const hasProfile = profileKind !== null;

  const permitted = (legacyRule: boolean, ...names: string[]) => isSuperadmin || (hasServerPermissions ? names.some(hasPermission) : legacyRule);
  const requestAllowed = (permission: string) => hasProfile && permitted(isWorkerRole || hasPermission(permission), permission);

  // Annual leave is granted per employee by HR; interns and freelancers never have it.
  const hasAnnualLeave = profileKind === 'employee' && user?.employee?.has_annual_leave === true;
  const leaveTypes = profileKind === 'freelancer'
    ? ALL_LEAVE_TYPES.filter((type) => type.value === 'permission' || type.value === 'sick' || type.value === 'day_off')
    : ALL_LEAVE_TYPES.filter((type) => type.value !== 'annual_leave' || hasAnnualLeave);

  return {
    roles,
    hasRole,
    hasPermission,
    profileKind,
    profileName: profile?.full_name ?? user?.name ?? '',
    company: profile?.company ?? null,
    canUseAttendance: hasProfile && permitted(true, 'View:AbsenHariIni'),
    canRequestLeave: requestAllowed('Create:LeaveRequest'),
    canRequestOvertime: requestAllowed('Create:OvertimeRequest'),
    canRequestCorrection: requestAllowed('Create:AttendanceCorrection'),
    canResign: profileKind === 'employee' && requestAllowed('Create:Resignation'),
    canSeeLeaveCalendar: !user?.intern && permitted(!hasRole('Intern') || isApproverRole, 'View:KalenderCuti'),
    canApprove: permitted(isApproverRole, 'View:ApprovalSaya'),
    canManageTeam: user?.access?.can_manage_team === true,
    isCoordinator: user?.access?.is_coordinator === true,
    wasteUrl: user?.access?.waste_url ?? null,
    isSuperadmin,
    // Older servers send no client_admin block, so the Kelola Klien menu stays hidden.
    isPic: user?.access?.client_admin?.is_pic === true,
    canManageCompanies: user?.access?.client_admin?.can_manage_companies === true,
    canManageAccounts: user?.access?.client_admin?.can_manage_accounts === true,
    hasAnnualLeave,
    leaveTypes,
    masterFacePhoto: profile?.master_face_photo ?? user?.master_face_photo ?? null,
    masterFaceVerifiedAt: profile?.master_face_verified_at ?? user?.master_face_verified_at ?? null,
  };
}
