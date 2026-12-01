<?php

namespace App\Http\Controllers;

use App\Services\ImpersonationService;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

/**
 * "Kembali ke akun saya" in the impersonation banner. Starting is a Filament action on Manajemen User.
 */
class ImpersonationController extends Controller
{
    public function leave(ImpersonationService $impersonation): RedirectResponse
    {
        $panel = Filament::getDefaultPanel();

        // A guest never gets the Superadmin's account back, even with a leftover id in the session.
        if (! Auth::check()) {
            session()->forget(ImpersonationService::SESSION_KEY);

            return redirect()->to($panel->getLoginUrl());
        }

        if (! $impersonation->isImpersonating()) {
            return redirect()->to($panel->getUrl());
        }

        if ($impersonation->stop() === null) {
            return redirect()->to($panel->getLoginUrl());
        }

        return redirect()->route('filament.admin.resources.users.index');
    }
}
