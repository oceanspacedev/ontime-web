<?php

namespace App\Services;

use App\Enums\SystemRole;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Superadmin support login: the Superadmin opens the web panel as another account to see what it sees,
 * then returns to their own account from the banner. Mobile API tokens are never involved.
 *
 * The Superadmin's id stays in the session while impersonating. Every start and end is written to the log.
 */
class ImpersonationService
{
    public const SESSION_KEY = 'impersonator_id';

    /**
     * Only a Superadmin, never as themselves or another Superadmin, never as an account that may not sign in,
     * and never while already impersonating.
     */
    public function canImpersonate(?User $impersonator, ?User $target): bool
    {
        return $impersonator !== null
            && $target !== null
            && ! $this->isImpersonating()
            && $impersonator->hasRole(SystemRole::Superadmin->value)
            && ! $target->is($impersonator)
            && ! $target->hasRole(SystemRole::Superadmin->value)
            && $target->canSignIn();
    }

    public function start(User $impersonator, User $target): void
    {
        abort_unless($this->canImpersonate($impersonator, $target), 403);

        $this->loginAs($target);
        session()->put(self::SESSION_KEY, $impersonator->getKey());

        Log::info('Impersonate: Superadmin mulai login sebagai akun lain.', [
            'impersonator_id' => $impersonator->getKey(),
            'impersonator_email' => $impersonator->email,
            'target_id' => $target->getKey(),
            'target_email' => $target->email,
            'ip' => request()->ip(),
        ]);
    }

    /**
     * Back to the Superadmin's own account. Returns null, after signing out completely, when that account
     * is gone or no longer a Superadmin.
     */
    public function stop(): ?User
    {
        $impersonator = $this->impersonator();
        $target = Auth::user();

        session()->forget(self::SESSION_KEY);

        if (! $impersonator?->hasRole(SystemRole::Superadmin->value)) {
            Auth::logout();
            session()->invalidate();
            session()->regenerateToken();

            return null;
        }

        $this->loginAs($impersonator);

        Log::info('Impersonate: Superadmin kembali ke akunnya sendiri.', [
            'impersonator_id' => $impersonator->getKey(),
            'impersonator_email' => $impersonator->email,
            'target_id' => $target?->getAuthIdentifier(),
            'target_email' => $target instanceof User ? $target->email : null,
            'ip' => request()->ip(),
        ]);

        return $impersonator;
    }

    public function isImpersonating(): bool
    {
        return session()->has(self::SESSION_KEY);
    }

    public function impersonator(): ?User
    {
        $impersonatorId = session()->get(self::SESSION_KEY);

        return $impersonatorId ? User::find($impersonatorId) : null;
    }

    /**
     * AuthenticateSession keeps the signed-in account's password hash in the session and signs out on a
     * mismatch, so the hash of the previous account is dropped and stored again for the new one.
     */
    private function loginAs(User $user): void
    {
        Auth::login($user);
        session()->forget('password_hash_'.Auth::getDefaultDriver());
    }
}
