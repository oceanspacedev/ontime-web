<?php

namespace App\Http\Controllers;

use App\Services\Core\CoreUserSynchronizer;
use App\Support\RolePermissions;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Spatie\Permission\Models\Permission;

class CoreSsoController extends Controller
{
    /**
     * Redirect the user to the Core SSO authorization page.
     */
    public function redirect()
    {
        // SSO is optional: without CORE_CLIENT_ID / CORE_CLIENT_SECRET / CORE_REDIRECT_URI
        // send people back to the regular email and password login instead of a broken redirect.
        if (blank(config('services.core.client_id')) || blank(config('services.core.client_secret')) || blank(config('services.core.redirect'))) {
            return redirect()->to(Filament::getLoginUrl());
        }

        return Socialite::driver('core')->redirect();
    }

    /**
     * Obtain the user information from the Core SSO.
     */
    public function callback(CoreUserSynchronizer $userSynchronizer)
    {
        try {
            $ssoUser = Socialite::driver('core')->user();

            // Sync user details and auto-link employee
            $user = $userSynchronizer->sync($ssoUser->getRaw());

            // Sync permissions. Core neither grants nor revokes the ones that are managed here only
            // (see RolePermissions::managedLocallyOnly()): what Core sends of those is dropped and what
            // the account already holds of them stays. Names the Roles page no longer offers
            // (RolePermissions::noLongerOffered()) are dropped as well, so Core cannot bring them back.
            if (isset($ssoUser->user['permissions']) && is_array($ssoUser->user['permissions'])) {
                $validPermissions = [];
                foreach ($ssoUser->user['permissions'] as $permissionName) {
                    if (! is_string($permissionName) || RolePermissions::managedLocallyOnly($permissionName) || RolePermissions::noLongerOffered($permissionName)) {
                        continue;
                    }

                    Permission::findOrCreate($permissionName, 'web');
                    $validPermissions[] = $permissionName;
                }

                $keptLocally = $user->getDirectPermissions()->pluck('name')
                    ->filter(fn (string $name): bool => RolePermissions::managedLocallyOnly($name))
                    ->all();

                $user->syncPermissions([...$validPermissions, ...$keptLocally]);
            }

            // Log the user in
            Auth::login($user);

            // Redirect to intended dashboard
            return redirect()->intended(config('filament.home_url', '/admin'));

        } catch (\Exception $e) {
            // Log or handle the exception appropriately
            return redirect('/')->withErrors(['error' => 'SSO Authentication failed: '.$e->getMessage()]);
        }
    }
}
