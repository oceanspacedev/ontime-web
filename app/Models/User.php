<?php

namespace App\Models;

use App\Enums\DataScope;
use App\Enums\SystemRole;
use App\Services\DataAccessService;
use App\Support\RolePermissions;
use App\Traits\HasNormalizedPhone;
use App\Traits\PreventsDeletionWhileInUse;
use Database\Factories\UserFactory;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['tenant_id', 'name', 'email', 'phone', 'password', 'is_active', 'data_scope'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasNormalizedPhone, HasRoles, Notifiable, PreventsDeletionWhileInUse;

    /**
     * Password hashes that were just checked against the typed password in this request, by user id.
     * A login that rehashes such a hash keeps the same password, so it must not sign the account out.
     *
     * @var array<int|string, string>
     */
    private static array $verifiedPasswordHashes = [];

    /**
     * Remember that the account's current password hash was just verified (Validated auth event).
     */
    public static function rememberVerifiedPassword(self $user): void
    {
        self::$verifiedPasswordHashes[$user->getKey()] = (string) $user->getAuthPassword();
    }

    /**
     * True when this password change is the automatic rehash on login: the old hash was the one just
     * verified in this request and it needed a rehash, so the plain password stays the same.
     */
    private function isPasswordRehashAfterLogin(): bool
    {
        $verifiedHash = self::$verifiedPasswordHashes[$this->getKey()] ?? null;
        unset(self::$verifiedPasswordHashes[$this->getKey()]);

        $previousHash = (string) $this->getOriginal('password');

        return $verifiedHash !== null
            && hash_equals($verifiedHash, $previousHash)
            && Hash::needsRehash($previousHash);
    }

    public function deletionBlockedReason(): ?string
    {
        $isNamedApprover = ApprovalFlow::query()->where('user_id', $this->id)->exists()
            || ApprovalRequestStep::query()->where('user_id', $this->id)->where('status', 'pending')->exists();

        if ($isNamedApprover) {
            return 'Tidak dapat menghapus akun ini karena menjadi approver pada alur persetujuan. Ganti approver-nya atau nonaktifkan akun.';
        }

        return null;
    }

    /**
     * The one account that owns this phone number, on the account itself or on its linked employee,
     * intern or freelancer record. A number shared by several accounts matches the one of them that
     * can sign in, and nobody when that is still ambiguous.
     */
    public static function findByPhone(string $phone): ?self
    {
        $digits = preg_replace('/\D/', '', $phone);
        if (empty($digits)) {
            return null;
        }

        $variants = array_values(array_unique(array_filter([
            $digits,
            str_starts_with($digits, '0') ? '62'.substr($digits, 1) : null,
            str_starts_with($digits, '62') ? '0'.substr($digits, 2) : null,
        ])));

        $userIds = static::query()->whereIn('phone', $variants)->pluck('id')
            ->merge(Employee::query()->whereIn('phone', $variants)->whereNotNull('user_id')->pluck('user_id'))
            ->merge(Intern::query()->whereIn('phone', $variants)->whereNotNull('user_id')->pluck('user_id'))
            ->merge(Freelancer::query()->whereIn('phone', $variants)->whereNotNull('user_id')->pluck('user_id'))
            ->map(fn ($id): int => (int) $id)
            ->unique();

        if ($userIds->count() === 1) {
            return static::query()->find($userIds->first());
        }

        // A number shared with an inactive account (for example a crew record of another Klien whose
        // contract ended) must not lock out the one account that can sign in.
        $usable = static::query()->whereIn('id', $userIds)->get()->filter(fn (User $user): bool => $user->canSignIn());

        return $usable->count() === 1 ? $usable->first() : null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'data_scope' => DataScope::class,
        ];
    }

    protected static function booted(): void
    {
        // An account made by a client's own account belongs to that client's Klien.
        static::creating(function (User $account): void {
            if ($account->tenant_id === null && ($actor = auth()->user()) instanceof User && ! $actor->isPlatformAdmin()) {
                $account->tenant_id = $actor->tenant_id;
            }
        });

        // A new password, from any path (Manajemen User, reset from the app, code), signs the account
        // out of the app on every device. The automatic rehash on login keeps the same password.
        static::updated(function (User $account): void {
            if ($account->wasChanged('password') && ! $account->isPasswordRehashAfterLogin()) {
                $account->tokens()->delete();
            }
        });
    }

    /**
     * Name of the role that holds every permission (SystemRole::Superadmin, through the Shield config).
     */
    public static function superAdminRoleName(): string
    {
        return (string) config('filament-shield.super_admin.name');
    }

    /**
     * The platform owner: outside every Klien, sees and manages everything.
     */
    public function isPlatformAdmin(): bool
    {
        return $this->hasRole(SystemRole::Superadmin->value);
    }

    /**
     * The owner of a Klien: an account of a Klien that may add its Badan Usaha ("Create:Company", the
     * PIC by default). Never the platform owner, who stands outside every Klien.
     */
    public function isTenantOwner(): bool
    {
        return $this->tenant_id !== null && ! $this->isPlatformAdmin() && $this->can('Create:Company');
    }

    /**
     * Accounts holding $permission, directly or through one of their roles. Unlike spatie's
     * permission() scope, a permission name that was never created matches nobody instead of throwing.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeHoldingPermission(Builder $query, string $permission): Builder
    {
        $named = fn (Builder $permissions): Builder => $permissions->where('name', $permission)->where('guard_name', 'web');

        return $query->where(fn (Builder $holders): Builder => $holders
            ->whereHas('permissions', $named)
            ->orWhereHas('roles.permissions', $named));
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    public function intern(): HasOne
    {
        return $this->hasOne(Intern::class);
    }

    public function freelancer(): HasOne
    {
        return $this->hasOne(Freelancer::class);
    }

    public function approvers(): HasMany
    {
        return $this->hasMany(Approver::class);
    }

    /**
     * Mobile app installs that receive this user's push notifications.
     */
    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    /**
     * Expo push tokens for the "expo" notification channel.
     *
     * @return list<string>
     */
    public function routeNotificationForExpo(): array
    {
        return $this->deviceTokens()->pluck('token')->all();
    }

    /**
     * Companies in this user's data access (used when data_scope is "companies").
     */
    public function accessibleCompanies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class)->withTimestamps();
    }

    /**
     * Divisions in this user's data access (used when data_scope is "divisions").
     * Sub-divisions are included automatically.
     */
    public function accessibleDivisions(): BelongsToMany
    {
        return $this->belongsToMany(Division::class)->withTimestamps();
    }

    public function dataScope(): DataScope
    {
        return DataAccessService::scopeOf($this);
    }

    /**
     * Set the data access level and its companies or divisions in one call.
     *
     * @param  list<int>  $companyIds
     * @param  list<int>  $divisionIds
     */
    public function grantDataAccess(DataScope $scope, array $companyIds = [], array $divisionIds = []): static
    {
        $this->forceFill(['data_scope' => $scope])->save();
        $this->accessibleCompanies()->sync($scope === DataScope::Companies ? $companyIds : []);
        $this->accessibleDivisions()->sync($scope === DataScope::Divisions ? $divisionIds : []);
        $this->unsetRelation('accessibleCompanies')->unsetRelation('accessibleDivisions');
        DataAccessService::flush();

        return $this;
    }

    /**
     * Drop company or division picks that the current data_scope does not use.
     */
    public function clearUnusedDataAccess(): void
    {
        $scope = $this->data_scope instanceof DataScope ? $this->data_scope : DataScope::tryFrom((string) $this->data_scope);

        if ($scope !== DataScope::Companies) {
            $this->accessibleCompanies()->detach();
        }

        if ($scope !== DataScope::Divisions) {
            $this->accessibleDivisions()->detach();
        }

        DataAccessService::flush();
    }

    public function canAccessWorker(?Model $worker): bool
    {
        return DataAccessService::canAccessWorker($this, $worker);
    }

    /**
     * Whether the data access reaches at least one company or division (always for the platform). What
     * the user may do there comes from their permissions.
     */
    public function canManageWorkers(): bool
    {
        return DataAccessService::canManageWorkers($this);
    }

    public function canManageWorker(?Model $worker): bool
    {
        return DataAccessService::canManageWorker($this, $worker);
    }

    public function canManagePlacement(int|string|null $companyId, int|string|null $divisionId): bool
    {
        return DataAccessService::canManagePlacement($this, $companyId, $divisionId);
    }

    /**
     * Companies whose settings this user manages. Null means every company.
     *
     * @return list<int>|null
     */
    public function manageableCompanyIds(): ?array
    {
        return DataAccessService::manageableCompanyIds($this);
    }

    public function canManageCompanySettings(): bool
    {
        return DataAccessService::canManageCompanySettings($this);
    }

    public function canManageCompany(int|string|null $companyId): bool
    {
        return DataAccessService::canManageCompany($this, $companyId);
    }

    /**
     * Whether $employee is this account's own employee profile, whose requests it follows.
     */
    public function canTrackApprovalProgressFor(?Employee $employee = null): bool
    {
        if (! $employee) {
            return false;
        }

        return (bool) $this->employee?->is($employee);
    }

    /**
     * The account may sign in: switched on, and its Klien (if any) is active.
     */
    public function canSignIn(): bool
    {
        // Only an account switched off explicitly is blocked; an unset flag counts as active, as before.
        if ($this->is_active === false) {
            return false;
        }

        if ($this->tenant_id === null) {
            return true;
        }

        // Account lists eager load the Klien; a single account check reads the flag.
        return (bool) ($this->relationLoaded('tenant') ? $this->tenant?->is_active : $this->tenant()->value('is_active'));
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // An inactive account, or an account of an inactive Klien, has no access.
        if (! $this->canSignIn()) {
            return false;
        }

        // Every page decides access by role, so an account without any role has nothing to do here.
        return $this->relationLoaded('roles') ? $this->roles->isNotEmpty() : $this->roles()->exists();
    }

    /**
     * "Masuk sebagai" (filament-impersonate) for holders of "Impersonate:User"; the Superadmin passes through
     * Gate::before. Without this method the package lets anyone who can open an account impersonate it.
     */
    public function canImpersonate(): bool
    {
        return $this->can(RolePermissions::IMPERSONATE);
    }

    /**
     * The signed-in impersonator may open the panel as this account when:
     * 1. it is not a Superadmin (whoever signs in as one passes every check through Gate::before);
     * 2. it may open the panel itself: an active account of an active Klien, with a role;
     * 3. its data reach lies inside the impersonator's (see hasReachWithin());
     * 4. every permission it holds is also held by the impersonator.
     *
     * Computed once per request for each pair, because the Users table asks for every row.
     */
    public function canBeImpersonated(): bool
    {
        $impersonator = Filament::auth()->user();

        return once(fn (): bool => $impersonator instanceof self
            && ! $this->isPlatformAdmin()
            && $this->canAccessPanel(Filament::getCurrentOrDefaultPanel())
            && $this->hasReachWithin($impersonator)
            && $this->hasNoPermissionBeyond($impersonator));
    }

    /**
     * The Superadmin reaches every account. Anyone else only an account of their own Klien whose Akses
     * Data is not wider than their own and whose worker profiles all lie inside their Akses Data; an
     * account without a worker profile needs Akses Data "Semua".
     */
    private function hasReachWithin(self $impersonator): bool
    {
        if (DataAccessService::hasGlobalAccess($impersonator)) {
            return true;
        }

        if (! DataAccessService::sameTenant($impersonator, $this) || ! DataAccessService::accountReachWithin($impersonator, $this)) {
            return false;
        }

        $this->loadMissing(['employee', 'intern', 'freelancer']);
        $workers = DataAccessService::ownProfiles($this);

        if ($workers === []) {
            return DataAccessService::canGrantAccess($impersonator, DataScope::All);
        }

        return collect($workers)->every(fn (Model $worker): bool => DataAccessService::canManageWorker($impersonator, $worker));
    }

    /**
     * Permissions through roles and direct ones. Skipped for the Superadmin, who passes every check
     * through Gate::before.
     */
    private function hasNoPermissionBeyond(self $impersonator): bool
    {
        if ($impersonator->isPlatformAdmin()) {
            return true;
        }

        $this->loadMissing(['permissions', 'roles.permissions']);

        return $this->getAllPermissions()
            ->pluck('name')
            ->diff($impersonator->getAllPermissions()->pluck('name'))
            ->isEmpty();
    }
}
