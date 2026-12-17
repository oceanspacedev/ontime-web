<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyLocation;
use App\Models\Division;
use App\Models\User;

/**
 * Who reaches which Klien settings from the app. The permission of the action ("Update:Company",
 * "Create:CompanyLocation", "ViewAny:User", ...) decides what the user may do, their data access and
 * Klien decide where. Not allowed answers 403; a record outside the user's reach answers 404, so another
 * client's data is never revealed.
 */
final class ClientAdminGate
{
    /**
     * The client_admin permissions the app uses to show its Klien menus.
     *
     * @return array{is_pic: bool, can_manage_companies: bool, can_create_company: bool, can_manage_accounts: bool}
     */
    public static function permissions(User $user): array
    {
        $addsCompanies = $user->isTenantOwner();

        return [
            'is_pic' => $addsCompanies,
            // The company menus also open for the owner of a Klien without any company yet, to add the first one.
            'can_manage_companies' => $user->can('ViewAny:Company') && ($user->canManageCompanySettings() || $addsCompanies),
            // The platform Superadmin adds companies from the web panel: from the app they would land outside every Klien.
            'can_create_company' => DataAccessService::canCreateCompany($user) && ! $user->isPlatformAdmin(),
            'can_manage_accounts' => self::managesAccounts($user),
        ];
    }

    /**
     * $permission (an action on a company setting, e.g. "Update:Company") and whole companies in the data access.
     */
    public static function ensureManagesCompanies(User $user, string $permission = 'ViewAny:Company'): void
    {
        abort_unless($user->can($permission) && $user->canManageCompanySettings(), 403, 'Pengaturan badan usaha hanya untuk PIC atau Admin badan usaha.');
    }

    public static function ensureCreatesCompanies(User $user): void
    {
        self::ensureNotPlatformAdmin($user);
        abort_unless(DataAccessService::canCreateCompany($user), 403, 'Hanya PIC yang bisa menambah badan usaha.');
    }

    /**
     * "<action>:User" (ViewAny, Create, Update) and a data access that reaches workers.
     */
    public static function ensureManagesAccounts(User $user, string $action = 'ViewAny'): void
    {
        abort_unless(self::managesAccounts($user, $action), 403, 'Akun & akses hanya untuk PIC atau Admin.');
    }

    private static function managesAccounts(User $user, string $action = 'ViewAny'): bool
    {
        // Akun & akses is the account menu ("ViewAny:User") first: "Create:User" alone is what a store
        // coordinator holds for "Buat Akun" on their crew, not the client's account management.
        return $user->can('ViewAny:User') && $user->can($action.':User') && $user->canManageWorkers();
    }

    /**
     * Adding accounts and companies from the app always lands in the user's Klien; the platform
     * Superadmin has none, so they do it from the web panel.
     */
    public static function ensureNotPlatformAdmin(User $user): void
    {
        abort_if($user->isPlatformAdmin(), 403, 'Superadmin mengelola klien lewat panel web.');
    }

    /**
     * A company in the user's reach, for an action needing $permission (e.g. "Update:Company" to edit
     * it or its attendance policy, "ViewAny:Division" to list its divisions).
     */
    public static function company(User $user, int|string $id, string $permission = 'ViewAny:Company'): Company
    {
        self::ensureManagesCompanies($user, $permission);
        $company = Company::query()->find($id);

        abort_unless($company && DataAccessService::canManageCompany($user, $company->id), 404, 'Badan usaha tidak ditemukan.');

        return $company;
    }

    public static function location(User $user, int|string $id, string $permission = 'Update:CompanyLocation'): CompanyLocation
    {
        self::ensureManagesCompanies($user, $permission);
        $location = CompanyLocation::query()->find($id);

        abort_unless($location && DataAccessService::canManageCompany($user, $location->company_id), 404, 'Lokasi tidak ditemukan.');

        return $location;
    }

    public static function division(User $user, int|string $id, string $permission = 'Update:Division'): Division
    {
        self::ensureManagesCompanies($user, $permission);
        $division = Division::query()->find($id);

        abort_unless($division && DataAccessService::canManageCompany($user, $division->company_id), 404, 'Divisi tidak ditemukan.');

        return $division;
    }

    /**
     * An account the user may edit ("Update:User"). Another client's account is not found; their own
     * account or one of their Klien beyond their reach (an Admin for a non-PIC Admin) is refused.
     */
    public static function account(User $user, int|string $id): User
    {
        self::ensureManagesAccounts($user, 'Update');
        $account = User::query()->find($id);

        $inReach = $account && ($user->isPlatformAdmin() || (DataAccessService::sameTenant($user, $account) && ! $account->isPlatformAdmin()));

        abort_unless($inReach, 404, 'Akun tidak ditemukan.');
        abort_if($account->is($user), 403, 'Anda tidak bisa mengubah akun sendiri.');
        abort_unless(app(ClientAccountService::class)->canManage($account), 403, 'Anda tidak bisa mengubah akun ini.');

        return $account;
    }

    /**
     * An account the user may read: one in their account list, or one they may edit. Anything else,
     * their own account included, is not found.
     */
    public static function readableAccount(User $user, int|string $id): User
    {
        self::ensureManagesAccounts($user);
        $accounts = app(ClientAccountService::class);
        $account = User::query()->find($id);

        $inReach = $account
            && ! $account->is($user)
            && ($user->isPlatformAdmin() || (DataAccessService::sameTenant($user, $account) && ! $account->isPlatformAdmin()))
            && ($accounts->manageableAccounts()->whereKey($account->getKey())->exists() || $accounts->canManage($account));

        abort_unless($inReach, 404, 'Akun tidak ditemukan.');

        return $account;
    }
}
