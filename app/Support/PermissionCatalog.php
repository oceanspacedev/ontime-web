<?php

namespace App\Support;

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;

/**
 * The permission names the application knows for the admin panel's guard: RolePermissions::all() (what
 * permissions:sync-super-role creates) together with what the Roles page offers (Shield's catalog). A row
 * of that guard under any other name is stale: nothing checks it and the Roles page cannot untick it.
 * Shared by permissions:prune-stale and foundation:audit. Reads only.
 */
final class PermissionCatalog
{
    public static function guard(): string
    {
        return Filament::getPanel('admin')->getAuthGuard();
    }

    /**
     * @return list<string>
     */
    public static function known(): array
    {
        // A deploy runs artisan commands before the config cache is rebuilt, so a cached config can
        // still be the previous release's and offer other names. Always read this release's file.
        if (app()->configurationIsCached()) {
            config(['filament-shield' => require config_path('filament-shield.php')]);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return array_values(array_unique([
            ...RolePermissions::all(),
            ...(FilamentShield::getEntitiesPermissions() ?? []),
        ]));
    }

    /**
     * Rows of the panel's guard whose name is not known. Compared in PHP, so the letter case counts
     * whatever the database collation is ("Assign:Bod" is not "Assign:BOD").
     *
     * @return Collection<int, Permission>
     */
    public static function stale(): Collection
    {
        $known = self::known();

        return Permission::query()
            ->where('guard_name', self::guard())
            ->orderBy('name')
            ->get()
            ->reject(fn (Permission $permission): bool => in_array($permission->name, $known, true))
            ->values();
    }
}
