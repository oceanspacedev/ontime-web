<?php

namespace App\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use STS\FilamentImpersonate\ImpersonateManager;

/**
 * The package clears an impersonation on logout or a new login without firing LeaveImpersonation,
 * so the end of that session would never reach the log. This manager writes it.
 */
class AuditedImpersonateManager extends ImpersonateManager
{
    private bool $quiet = false;

    public function enter(Authenticatable $from, Authenticatable $to, ?string $guardName = null): bool
    {
        // A failed enter() clears the keys it just wrote; that is not the end of a session.
        return $this->quietly(fn (): bool => parent::enter($from, $to, $guardName));
    }

    public function leave(): bool
    {
        $impersonatorId = $this->getImpersonatorId();
        $impersonatedId = $this->impersonatedId();

        // A successful leave() fires LeaveImpersonation, which the application logs.
        $left = $this->quietly(fn (): bool => parent::leave());

        if (! $left && $impersonatorId !== null) {
            $this->logEnded($impersonatorId, $impersonatedId);
        }

        return $left;
    }

    public function clear(): void
    {
        if (! $this->quiet && $this->isImpersonating()) {
            $this->logEnded($this->getImpersonatorId(), $this->impersonatedId());
        }

        parent::clear();
    }

    private function quietly(callable $callback): bool
    {
        $this->quiet = true;

        try {
            return $callback();
        } finally {
            $this->quiet = false;
        }
    }

    private function impersonatedId(): int|string|null
    {
        // Null after logout: the guard has already dropped the user by then.
        return auth()->guard($this->getImpersonatorGuardUsingName())->id();
    }

    private function logEnded(int|string|null $impersonatorId, int|string|null $impersonatedId): void
    {
        Log::info('Impersonation ended.', [
            'impersonator_id' => $impersonatorId,
            'impersonated_id' => $impersonatedId,
            'ip' => request()->ip(),
        ]);
    }
}
