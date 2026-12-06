<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Superadmin role must hold every permission that exists, so the Roles page shows the real
     * state; a deploy that only runs `migrate` gets it here. A new installation has no role yet: there
     * the seeder makes it.
     */
    public function up(): void
    {
        $tables = config('permission.table_names');

        if (! Schema::hasTable($tables['permissions'])
            || ! Schema::hasTable($tables['roles'])
            || ! Schema::hasTable($tables['role_has_permissions'])) {
            return;
        }

        if (! DB::table($tables['roles'])->where('name', User::superAdminRoleName())->exists()) {
            return;
        }

        if (Artisan::call('permissions:sync-super-role') !== 0) {
            throw new RuntimeException('permissions:sync-super-role gagal: '.trim(Artisan::output()));
        }
    }

    /**
     * Nothing to undo: which permissions were created or attached here is not recorded.
     */
    public function down(): void
    {
        //
    }
};
