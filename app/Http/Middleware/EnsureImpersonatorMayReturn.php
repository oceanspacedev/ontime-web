<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use STS\FilamentImpersonate\Facades\Impersonation;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the "back to my account" route. The package would sign the impersonator back in even when
 * that account was deleted, deactivated or lost the right to impersonate in the meantime.
 */
class EnsureImpersonatorMayReturn
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Impersonation::isImpersonating()) {
            return $next($request);
        }

        $panel = Filament::getCurrentOrDefaultPanel();
        $guard = auth()->guard(Impersonation::getImpersonatorGuardUsingName() ?? $panel->getAuthGuard());
        $impersonator = Impersonation::getImpersonator();

        if ($guard->check()
            && $impersonator instanceof User
            && $impersonator->canAccessPanel($panel)
            && $impersonator->canImpersonate()) {
            return $next($request);
        }

        if ($guard->check()) {
            Log::warning('Impersonation ended: the impersonator may not return.', [
                'impersonator_id' => Impersonation::getImpersonatorId(),
                'impersonated_id' => $guard->id(),
                'ip' => $request->ip(),
            ]);
        }

        // Leftover keys of a guest, or an impersonator who may not come back: end the whole session.
        Impersonation::clear();
        $guard->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->to($panel->getLoginUrl() ?? '/');
    }
}
