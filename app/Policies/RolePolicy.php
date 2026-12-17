<?php

namespace App\Policies;

use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * Roles and their permissions are shared by every Klien, so only the platform owner changes them:
 * a client's account editing a role would change what every other client's accounts may do.
 */
class RolePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isPlatformAdmin();
    }

    public function view(User $user, Role $role): bool
    {
        return $user->isPlatformAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isPlatformAdmin();
    }

    public function update(User $user, Role $role): bool
    {
        return $user->isPlatformAdmin();
    }

    public function delete(User $user, Role $role): bool
    {
        return $user->isPlatformAdmin();
    }
}
