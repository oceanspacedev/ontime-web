<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Horizon and the Log Viewer have their own routes outside the panel, so the panel's canAccessPanel() check
 * never runs for them. A session that was opened before the account (or its Klien) was switched off is
 * refused here, on the UI and the API routes of both tools, before any gate is asked: the Superadmin passes
 * every gate through Gate::before.
 */
class RefuseDeactivatedAccount
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Guests go on to the tool's own authorization, which refuses them.
        if ($user !== null && ! ($user instanceof User && $user->canSignIn())) {
            abort(403);
        }

        return $next($request);
    }
}
