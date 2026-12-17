<?php

namespace App\Filament\Concerns;

use App\Enums\DataScope;
use App\Enums\SystemRole;
use App\Models\Company;
use App\Models\Division;
use App\Models\User;
use App\Services\DataAccessService;
use App\Support\RolePermissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;
use Spatie\Permission\Models\Role;
use WeakMap;

/**
 * Shared access rules for resources. Permissions (the Roles page, "Action:Model" such as
 * "Update:Employee") say what a user may do; the user's data access (DataAccessService) and Klien say
 * for which companies and workers:
 *
 * - Company settings (companies, divisions, locations, shifts, approval flows): data access "Semua"
 *   or "Badan Usaha".
 * - Workers and their records: every data access level except "Pribadi", following placement.
 */
trait ScopesToManagedCompanies
{
    use EnforcesResourceDeleteAuthorization;

    /**
     * accountRolesBeyond() per signed-in user object, so an account list does not query the roles per row.
     *
     * @var WeakMap<User, array{signature: string, roles: list<string>}>|null
     */
    private static ?WeakMap $accountRolesBeyondCache = null;

    // ── Permissions ────────────────────────────────────────────────────────

    /**
     * The permission of an action on this resource's model, e.g. "Update:Division".
     */
    public static function permissionFor(string $action): string
    {
        return $action.':'.class_basename(static::getModel());
    }

    /**
     * Whether the signed-in user holds the permission of an action on this resource's model.
     */
    public static function userCan(string $action): bool
    {
        return (bool) auth()->user()?->can(static::permissionFor($action));
    }

    // ── Company settings ───────────────────────────────────────────────────

    /**
     * The permission, and whole companies in the user's data access.
     */
    public static function canManageCompanyData(string $action = 'ViewAny'): bool
    {
        $user = auth()->user();

        return $user !== null && static::userCan($action) && $user->canManageCompanySettings();
    }

    /**
     * Limit a query to the companies whose settings are in the user's data access.
     */
    public static function scopeToManagedCompanies(Builder $query, ?string $column = null): Builder
    {
        $user = auth()->user();

        return static::whereCompanyIn($query, $user ? $user->manageableCompanyIds() : [], $column);
    }

    /**
     * Company select options for company settings.
     *
     * @return array<int, string>
     */
    public static function managedCompanyOptions(bool $activeOnly = true): array
    {
        return static::companyOptions(static::scopeToManagedCompanies(Company::query(), 'id'), $activeOnly);
    }

    // ── Workers ────────────────────────────────────────────────────────────

    /**
     * The permission, and a data access that reaches at least one company or division.
     */
    public static function canManageWorkerData(string $action = 'ViewAny'): bool
    {
        $user = auth()->user();

        return $user !== null && static::userCan($action) && $user->canManageWorkers();
    }

    /**
     * Limit a workers table (employees, interns, freelancers) to the workers in the user's data access.
     */
    public static function scopeToManagedWorkers(Builder $query): Builder
    {
        $user = auth()->user();

        return $user && $user->canManageWorkers()
            ? DataAccessService::scopeWorkers($query, $user, includeOwn: false)
            : $query->whereRaw('1 = 0');
    }

    /**
     * Limit a company-owned query (e.g. shifts) to the companies the current user may place workers in.
     */
    public static function scopeToPlaceableCompanies(Builder $query, ?string $column = null): Builder
    {
        $user = auth()->user();

        if (! $user || ! $user->canManageWorkers()) {
            return $query->whereRaw('1 = 0');
        }

        return static::whereCompanyIn($query, DataAccessService::placeableCompanyIds($user), $column);
    }

    /**
     * Company select options for placing workers.
     *
     * @return array<int, string>
     */
    public static function placeableCompanyOptions(bool $activeOnly = true): array
    {
        return static::companyOptions(static::scopeToPlaceableCompanies(Company::query(), 'id'), $activeOnly);
    }

    public static function canPlaceInCompany(int|string|null $companyId): bool
    {
        $user = auth()->user();

        if (! $companyId || ! $user || ! $user->canManageWorkers()) {
            return false;
        }

        $companyIds = DataAccessService::placeableCompanyIds($user);

        return $companyIds === null || in_array((int) $companyId, $companyIds, true);
    }

    /**
     * Limit a divisions query to the divisions the current user may place workers in.
     */
    public static function scopeToPlaceableDivisions(Builder $query): Builder
    {
        $user = auth()->user();

        if (! $user || ! $user->canManageWorkers()) {
            return $query->whereRaw('1 = 0');
        }

        $divisionIds = DataAccessService::placeableDivisionIds($user);

        return $divisionIds !== null
            ? $query->whereIn($query->qualifyColumn('id'), $divisionIds)
            : static::whereCompanyIn($query, DataAccessService::placeableCompanyIds($user), $query->qualifyColumn('company_id'));
    }

    /**
     * Division select options of a company, limited to the divisions the current user may place workers in.
     *
     * @return array<int, string>
     */
    public static function placeableDivisionOptions(int|string|null $companyId, bool $activeOnly = true): array
    {
        if (! $companyId) {
            return [];
        }

        return static::scopeToPlaceableDivisions(Division::query())
            ->where('company_id', $companyId)
            ->when($activeOnly, fn (Builder $query) => $query->where('is_active', true))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * The permission of $action on this resource, and the worker this record belongs to in the user's data access.
     */
    public static function canManageWorkerRecord(Model $record, string $action = 'Update'): bool
    {
        $user = auth()->user();

        if (! $user || ! static::userCan($action)) {
            return false;
        }

        $worker = $record->employee ?? $record->intern ?? $record->freelancer;

        return $user->canManageWorker($worker);
    }

    // ── Accounts ───────────────────────────────────────────────────────────

    /**
     * Roles the current user may hand out (an allow-list, see grantableRoleNames()).
     *
     * @return array<string, string>
     */
    public static function assignableRoleOptions(): array
    {
        $grantable = static::grantableRoleNames(auth()->user());

        return Role::query()
            ->when($grantable !== null, fn (Builder $query) => $query->whereIn('name', $grantable))
            ->orderBy('name')
            ->pluck('name', 'name')
            ->all();
    }

    /**
     * Roles $user may hand out: each role whose "Assign:<Role>" permission they hold; null means every role
     * (the platform owner). Nobody else ever hands out Superadmin or PIC, which have no Assign permission.
     *
     * @return list<string>|null
     */
    protected static function grantableRoleNames(?User $user): ?array
    {
        if ($user?->isPlatformAdmin()) {
            return null;
        }

        if ($user === null) {
            return [];
        }

        // Read from the user's own permissions (roles and permissions are loaded once per user object), so
        // an account list asking this per row does not query the roles table again.
        return $user->getAllPermissions()
            ->pluck('name')
            ->filter(fn (string $name): bool => str_starts_with($name, RolePermissions::ASSIGN_PREFIX))
            ->map(fn (string $name): string => substr($name, strlen(RolePermissions::ASSIGN_PREFIX)))
            ->reject(fn (string $role): bool => in_array($role, [SystemRole::Superadmin->value, SystemRole::Pic->value], true))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Roles whose accounts $user may not manage: every role $user cannot grant, custom roles included.
     *
     * @return list<string>
     */
    protected static function accountRolesBeyond(User $user): array
    {
        $grantable = static::grantableRoleNames($user);

        if ($grantable === null) {
            return [];
        }

        // Asked once per listed account: kept per signed-in user object, and again when their roles change.
        self::$accountRolesBeyondCache ??= new WeakMap;
        $signature = implode('|', $grantable);
        $cached = self::$accountRolesBeyondCache[$user] ?? null;

        if ($cached !== null && $cached['signature'] === $signature) {
            return $cached['roles'];
        }

        $roles = Role::query()
            ->whereNotIn('name', $grantable)
            ->pluck('name')
            ->merge([SystemRole::Superadmin->value, SystemRole::Pic->value])
            ->unique()
            ->values()
            ->all();

        self::$accountRolesBeyondCache[$user] = ['signature' => $signature, 'roles' => $roles];

        return $roles;
    }

    /**
     * Whether $user reaches login accounts without a worker profile: data access "Semua" only. A
     * division- or company-scoped account cannot tell whose an unlinked account is.
     */
    protected static function canReachUnlinkedAccounts(User $user): bool
    {
        return DataAccessService::canGrantAccess($user, DataScope::All);
    }

    /**
     * Whether the current user may do $action ("Update", "Delete") on this login account. Nobody acts on
     * their own account here; others need the "<action>:User" permission, an account of their own Klien
     * holding only roles they may grant, and the account's worker (or, unlinked, data access "Semua")
     * inside their data access.
     */
    public static function canManageAccount(?User $account, string $action = 'Update'): bool
    {
        $user = auth()->user();

        if (! $user || ! $account || $account->is($user)) {
            return false;
        }

        if ($user->isPlatformAdmin()) {
            return true;
        }

        if (! $user->can($action.':User') || $account->hasAnyRole(static::accountRolesBeyond($user))) {
            return false;
        }

        // Another client's account is never in reach, whatever its data access says.
        if (! DataAccessService::sameTenant($user, $account) || ! $user->canManageWorkers()) {
            return false;
        }

        // Accounts usually come from a table with these relations already loaded; loadMissing keeps
        // a single account check from lazy loading.
        if (! DataAccessService::accountReachWithin($user, $account)) {
            return false;
        }

        $account->loadMissing(['employee', 'intern', 'freelancer']);
        $workers = array_filter([$account->employee, $account->intern, $account->freelancer]);

        if ($workers === []) {
            return static::canReachUnlinkedAccounts($user);
        }

        return collect($workers)->contains(fn (Model $worker): bool => $user->canManageWorker($worker));
    }

    /**
     * Limit a users query to the accounts the current user may manage (see canManageAccount()).
     * Accounts without a worker profile are included for an account with data access "Semua", unless
     * $includeUnlinked is false.
     */
    public static function scopeToManageableAccounts(Builder $query, bool $includeUnlinked = true): Builder
    {
        $user = auth()->user();

        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isPlatformAdmin()) {
            return $query;
        }

        if (! $user->can('ViewAny:User') || ! $user->canManageWorkers()) {
            return $query->whereRaw('1 = 0');
        }

        // Another client's accounts are never in reach, linked or not.
        $query->when(
            $user->tenant_id === null,
            fn (Builder $tenant) => $tenant->whereNull($tenant->qualifyColumn('tenant_id')),
            fn (Builder $tenant) => $tenant->where($tenant->qualifyColumn('tenant_id'), $user->tenant_id),
        );

        // Accounts with data access wider than the user's own (a BOD or Approver of another company) are out of reach.
        $outOfReach = User::query()
            ->when(
                $user->tenant_id === null,
                fn (Builder $tenant) => $tenant->whereNull('tenant_id'),
                fn (Builder $tenant) => $tenant->where('tenant_id', $user->tenant_id),
            )
            ->where('data_scope', '!=', DataScope::Own->value)
            ->with(['roles', 'accessibleCompanies', 'accessibleDivisions'])
            ->get(['id', 'tenant_id', 'data_scope'])
            ->reject(fn (User $account): bool => DataAccessService::accountReachWithin($user, $account))
            ->modelKeys();

        return $query
            ->whereKeyNot($user->getKey())
            ->whereNotIn($query->getModel()->getQualifiedKeyName(), $outOfReach)
            ->whereDoesntHave('roles', fn (Builder $roles) => $roles->whereIn('name', static::accountRolesBeyond($user)))
            ->where(fn (Builder $scope) => $scope
                ->when($includeUnlinked && static::canReachUnlinkedAccounts($user), fn (Builder $linkable) => $linkable->orWhere(fn (Builder $unlinked) => $unlinked->whereDoesntHave('employee')->whereDoesntHave('intern')->whereDoesntHave('freelancer')))
                ->orWhereHas('employee', fn (Builder $worker) => DataAccessService::scopeWorkers($worker, $user, includeOwn: false))
                ->orWhereHas('intern', fn (Builder $worker) => DataAccessService::scopeWorkers($worker, $user, includeOwn: false))
                ->orWhereHas('freelancer', fn (Builder $worker) => DataAccessService::scopeWorkers($worker, $user, includeOwn: false)));
    }

    /**
     * Accounts the current user may link to a worker: within reach (so within the user's Klien) and not
     * linked to any employee, intern or freelancer yet, since one account checks in as one worker. With
     * a company, only accounts of that company's Klien (this matters for a Superadmin, who reaches all).
     *
     * @return array<int, string>
     */
    public static function assignableUserOptions(int|string|null $companyId = null): array
    {
        $tenantId = filled($companyId) ? Company::query()->whereKey($companyId)->value('tenant_id') : null;

        return static::scopeToManageableAccounts(User::query())
            ->whereDoesntHave('employee')
            ->whereDoesntHave('intern')
            ->whereDoesntHave('freelancer')
            ->when($tenantId !== null, fn (Builder $query) => $query->where('tenant_id', $tenantId))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Keep a worker number (NIP, NIS, freelancer number) unique inside one Klien: the Klien of the
     * chosen company, else the current user's. Numbers of other clients never block it, and the
     * error never reveals them.
     */
    public static function uniqueWithinTenant(Unique $rule, int|string|null $companyId): Unique
    {
        $tenantId = filled($companyId)
            ? Company::query()->whereKey($companyId)->value('tenant_id')
            : auth()->user()?->tenant_id;

        $companyIds = Company::query()
            ->when($tenantId === null, fn (Builder $query) => $query->whereNull('tenant_id'), fn (Builder $query) => $query->where('tenant_id', $tenantId))
            ->pluck('id')
            ->all();

        return $rule->whereIn('company_id', $companyIds === [] ? [0] : $companyIds);
    }

    /**
     * @param  list<int>|null  $companyIds  null means every company
     */
    private static function whereCompanyIn(Builder $query, ?array $companyIds, ?string $column): Builder
    {
        if ($companyIds === null) {
            return $query;
        }

        return $companyIds === []
            ? $query->whereRaw('1 = 0')
            : $query->whereIn($column ?? $query->qualifyColumn('company_id'), $companyIds);
    }

    /**
     * @return array<int, string>
     */
    private static function companyOptions(Builder $query, bool $activeOnly): array
    {
        return $query
            ->when($activeOnly, fn (Builder $active) => $active->where('is_active', true))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}
