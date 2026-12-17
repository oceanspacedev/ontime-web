<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sessions started by the former "Login sebagai" (staging only) hold the impersonator's id under a key
 * nothing reads anymore, so such a browser would stay signed in as the other account without a banner
 * or a way back. The first request of such a session ends it.
 */
class EndLegacyImpersonationSession
{
    public const LEGACY_SESSION_KEY = 'impersonator_id';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! $request->session()->has(self::LEGACY_SESSION_KEY)) {
            return $next($request);
        }

        $panel = Filament::getCurrentOrDefaultPanel();

        auth()->guard($panel->getAuthGuard())->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->to($panel->getLoginUrl() ?? '/');
    }
}
