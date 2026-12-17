<?php

namespace App\Providers;

use App\Enums\SystemRole;
use App\Filament\Resources\ApprovalFlows\ApprovalFlowResource;
use App\Models\User;
use App\Services\Face\BasicFaceVerifier;
use App\Services\Face\CompreFaceVerifier;
use App\Services\Face\FaceVerifier;
use App\Services\SessionResolver;
use App\Support\AuditedImpersonateManager;
use App\Support\IdleApiTokens;
use App\Support\ObservabilityAccess;
use App\Support\StorageUrl;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Illuminate\Auth\Events\Validated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use STS\FilamentImpersonate\Events\EnterImpersonation;
use STS\FilamentImpersonate\Events\LeaveImpersonation;
use STS\FilamentImpersonate\ImpersonateManager;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Registered early on purpose: panel plugins build their asset URLs (favicon, logos) while the panel is
        // being configured, before boot(). An https APP_URL (production) makes every generated link https, even
        // when a proxy hides it from the request.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // One resolver per request (or job): its holiday and first-roster-row caches then serve every caller
        // of the request instead of being read again by each service that asks.
        $this->app->scoped(SessionResolver::class);

        // Logs the end of an impersonation that the package ends silently (logout, new login).
        $this->app->scoped(ImpersonateManager::class, AuditedImpersonateManager::class);

        $this->app->bind(FaceVerifier::class, fn (Application $app): FaceVerifier => match (config('services.face.driver')) {
            'compreface' => $app->make(CompreFaceVerifier::class),
            default => $app->make(BasicFaceVerifier::class),
        });
    }

    public function boot(): void
    {
        Model::preventLazyLoading(! app()->isProduction());

        if (PHP_OS_FAMILY === 'Windows' && $this->app->runningInConsole()) {
            ServeCommand::$passthroughVariables = array_values(array_unique([
                ...ServeCommand::$passthroughVariables,
                'TEMP',
                'TMP',
                'TMPDIR',
            ]));
        }

        ObservabilityAccess::register();

        foreach (config('filesystems.disks') as $name => $disk) {
            if (($disk['driver'] ?? null) === 'local' && ($disk['serve'] ?? false)) {
                StorageUrl::serveInline(Storage::disk($name));
            }
        }

        Gate::before(function ($user, string $ability) {
            return $user instanceof User && $user->isPlatformAdmin() ? true : null;
        });

        // API tokens of deactivated accounts (for example after an approved resignation) or of accounts of
        // an inactive Klien stop working, and so do tokens left unused for longer than sanctum.idle_expiration.
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid): bool => $isValid
                && $token->tokenable instanceof User
                && $token->tokenable->canSignIn()
                && ! IdleApiTokens::isIdle($token),
        );

        // A login that rehashes the password keeps the same password, so it must not revoke the
        // account's app tokens (see User::updated).
        Event::listen(Validated::class, function (Validated $event): void {
            if ($event->user instanceof User) {
                User::rememberVerifiedPassword($event->user);
            }
        });

        $this->protectSystemRoles();
        $this->logImpersonation();
        $this->nameApprovalFlowPermissions();
        $this->explainBlockedDeletions();
        $this->limitOtpLogin();
        $this->limitPasswordLogin();
        $this->limitClientAccountCredentials();
    }

    /**
     * Each new account and password reset from the app sends credentials over WhatsApp: 10 a minute
     * per signed-in user.
     */
    private function limitClientAccountCredentials(): void
    {
        RateLimiter::for('client-account-credentials', fn (Request $request): Limit => Limit::perMinute(10)
            ->by('client-account-credentials:'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->response(fn (Request $request, array $headers) => response()->json(
                ['message' => 'Terlalu banyak permintaan. Silakan coba lagi sebentar lagi.', 'retry_after' => (int) ($headers['Retry-After'] ?? 60)],
                429,
                $headers,
            )));
    }

    /**
     * Password guessing on the API login: 5 tries a minute per email from one address, 20 a minute
     * per address overall.
     */
    private function limitPasswordLogin(): void
    {
        $tooMany = fn (Request $request, array $headers) => response()->json(
            ['message' => 'Terlalu banyak percobaan masuk. Silakan coba lagi sebentar lagi.', 'retry_after' => (int) ($headers['Retry-After'] ?? 60)],
            429,
            $headers,
        );

        // A malformed (non-string) email is left to validation, which answers 422, instead of breaking the key.
        RateLimiter::for('api-login', fn (Request $request): array => [
            Limit::perMinute(5)->by('api-login:'.(is_string($email = $request->input('email')) ? mb_strtolower(trim($email)) : '').'|'.$request->ip())->response($tooMany),
            Limit::perMinute(20)->by('api-login-ip:'.$request->ip())->response($tooMany),
        ]);
    }

    /**
     * Per-address ceilings for the OTP login endpoints. The per-number and per-email limits live in
     * the OTP services themselves, the same ones the web login pages use.
     */
    private function limitOtpLogin(): void
    {
        RateLimiter::for('api-otp-request', fn (Request $request): Limit => Limit::perMinute(10)->by('api-otp-request:'.$request->ip()));
        RateLimiter::for('api-otp-verify', fn (Request $request): Limit => Limit::perMinute(20)->by('api-otp-verify:'.$request->ip()));
    }

    /**
     * The application finds these roles by name and guard, so they must not be renamed, moved to another
     * guard or deleted from the Roles page. Gate::before lets Superadmin past any RolePolicy, hence the
     * model events.
     */
    private function protectSystemRoles(): void
    {
        Role::deleting(fn (Role $role): bool => ! SystemRole::isSystemRole($role->name));

        Role::updating(function (Role $role): void {
            if (! SystemRole::isSystemRole((string) $role->getOriginal('name'))) {
                return;
            }

            if ($role->isDirty('name')) {
                throw ValidationException::withMessages([
                    'data.name' => 'Nama role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi.',
                ]);
            }

            if ($role->isDirty('guard_name')) {
                throw ValidationException::withMessages([
                    'data.guard_name' => 'Guard role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi.',
                ]);
            }
        });
    }

    /**
     * "Masuk sebagai" opens the panel as another account, so every start and end is written to the
     * application log.
     */
    protected function logImpersonation(): void
    {
        Event::listen(EnterImpersonation::class, function (EnterImpersonation $event): void {
            Log::info('Impersonation started.', [
                'impersonator_id' => $event->impersonator->getAuthIdentifier(),
                'impersonated_id' => $event->impersonated->getAuthIdentifier(),
                'ip' => request()->ip(),
            ]);
        });

        Event::listen(LeaveImpersonation::class, function (LeaveImpersonation $event): void {
            Log::info('Impersonation ended.', [
                'impersonator_id' => $event->impersonator->getAuthIdentifier(),
                'impersonated_id' => $event->impersonated?->getAuthIdentifier(),
                'ip' => request()->ip(),
            ]);
        });
    }

    /**
     * Alur Persetujuan lists companies, so Shield would name its permissions "Action:Company" on the
     * Roles page. The resource checks "Action:ApprovalFlow"; offer those names there instead.
     */
    private function nameApprovalFlowPermissions(): void
    {
        // $affix is null when Shield asks about a custom permission; null keeps Shield's own name.
        FilamentShield::buildPermissionKeyUsing(
            fn (string $entity, ?string $affix, string $case, string $separator): ?string => $entity === ApprovalFlowResource::class
                ? FilamentShield::defaultPermissionKeyBuilder($affix, $separator, 'ApprovalFlow', $case)
                : null,
        );
    }

    /**
     * Models using PreventsDeletionWhileInUse cancel their own delete. Show the reason
     * instead of silently doing nothing.
     */
    private function explainBlockedDeletions(): void
    {
        DeleteAction::configureUsing(function (DeleteAction $action): void {
            $action
                ->failureNotificationTitle('Data tidak dapat dihapus')
                ->failureNotificationBody(fn (Model $record): ?string => match (true) {
                    method_exists($record, 'deletionBlockedReason') => $record->deletionBlockedReason(),
                    $record instanceof Role && SystemRole::isSystemRole($record->name) => 'Role sistem dipakai langsung oleh aplikasi dan tidak boleh dihapus.',
                    default => null,
                });
        });

        DeleteBulkAction::configureUsing(function (DeleteBulkAction $action): void {
            $action
                ->authorizeIndividualRecords()
                ->missingBulkProcessingFailureNotificationMessage(
                    fn (int $failureCount): string => "{$failureCount} data tidak dihapus karena masih dipakai oleh data lain atau dilindungi sistem.",
                );
        });
    }
}
