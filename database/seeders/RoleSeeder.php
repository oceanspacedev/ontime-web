<?php

namespace Database\Seeders;

use App\Enums\SystemRole;
use App\Support\RolePermissions;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Spatie\Permission\Models\Role;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Generate Filament Shield permissions, plus the ones the code checks that Shield does not generate.
        $exitCode = Artisan::call('shield:generate', [
            '--all' => true,
            '--option' => 'permissions',
            '--panel' => 'admin',
            '--no-interaction' => true,
        ]);

        if ($exitCode !== 0) {
            throw new RuntimeException('shield:generate gagal: '.trim(Artisan::output()));
        }

        RolePermissions::ensurePermissionsExist();

        // 2. Every system role with exactly its default permissions (see RolePermissions::defaults()).
        foreach (SystemRole::names() as $roleName) {
            $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
            RolePermissions::syncDefaults($role, keepExisting: false);
        }
    }
}
