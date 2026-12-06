<?php

namespace App\Console\Commands;

use App\Support\PermissionCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permission rows that are neither offered on the Roles page nor known to the code (old Shield names,
 * boxes that were removed) do nothing, but permissions:sync-super-role attaches them to the Superadmin
 * role and saving a role on the Roles page drops them from it. Lists them; deletes them only with
 * --force, after a person has read the list. Never called from a migration, a seeder or the sync
 * command. Rows of other guards are never touched.
 */
class PruneStalePermissions extends Command
{
    protected $signature = 'permissions:prune-stale {--force : Hapus baris yang terdaftar}';

    protected $description = 'Daftar permission usang (tidak ditawarkan halaman Roles dan tidak dikenal kode); hapus hanya dengan --force';

    public function handle(): int
    {
        $stale = PermissionCatalog::stale();

        if ($stale->isEmpty()) {
            $this->info('Tidak ada permission usang.');

            return self::SUCCESS;
        }

        $ids = $stale->modelKeys();
        $key = config('permission.column_names.permission_pivot_key') ?? 'permission_id';
        $roleTable = config('permission.table_names.role_has_permissions');
        $modelTable = config('permission.table_names.model_has_permissions');
        $roles = DB::table($roleTable)->whereIn($key, $ids)->selectRaw("{$key} as id, count(*) as total")->groupBy($key)->pluck('total', 'id');
        $users = DB::table($modelTable)->whereIn($key, $ids)->selectRaw("{$key} as id, count(*) as total")->groupBy($key)->pluck('total', 'id');

        $this->table(['Permission', 'Role', 'User (langsung)'], $stale->map(fn (Permission $permission): array => [
            $permission->name,
            (int) ($roles[$permission->getKey()] ?? 0),
            (int) ($users[$permission->getKey()] ?? 0),
        ])->all());

        if (! $this->option('force')) {
            $this->line(sprintf('%d permission usang ditemukan. Jalankan dengan --force untuk menghapusnya.', $stale->count()));

            return self::SUCCESS;
        }

        DB::transaction(function () use ($stale, $ids, $key, $roleTable, $modelTable): void {
            DB::table($roleTable)->whereIn($key, $ids)->delete();
            DB::table($modelTable)->whereIn($key, $ids)->delete();
            $stale->each(fn (Permission $permission) => $permission->delete());
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->info(sprintf('%d permission usang dihapus.', $stale->count()));

        return self::SUCCESS;
    }
}
