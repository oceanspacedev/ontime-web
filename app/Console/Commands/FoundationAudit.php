<?php

namespace App\Console\Commands;

use App\Enums\SystemRole;
use App\Models\User;
use App\Support\PermissionCatalog;
use App\Support\RolePermissions;
use Closure;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The data that has to be looked at on a server before a release, in one read-only command: it never
 * inserts, updates, deletes, writes a cache or dispatches anything, and it reads the permission tables
 * with the query builder so that not even the permission cache is filled. A check that cannot run prints
 * "dilewati: <alasan>". People are shown by id and name only.
 */
class FoundationAudit extends Command
{
    protected $signature = 'foundation:audit';

    protected $description = 'Cek data fondasi sebelum rilis (hanya membaca): environment, role super, pemegang permission sensitif, permission usang';

    private const SENSITIVE = ['View:Horizon', 'View:LogViewer', 'Download:LogViewer', 'Delete:LogViewer', 'Impersonate:User'];

    private string $guard;

    /** @var Collection<int, string> permission id => name, of the panel's guard */
    private Collection $permissions;

    /** @var Collection<int, Collection<int, string>> permission id => role names */
    private Collection $roleHolders;

    /** @var Collection<int, Collection<int, string>> permission id => "#id name" of accounts holding it directly */
    private Collection $userHolders;

    public function handle(): int
    {
        $this->block('APP_ENV', fn () => $this->line((string) config('app.env')));

        $this->block('Cache, antrean, dan prefix (nilai config)', fn () => $this->table(['Kunci', 'Nilai'], [
            ['cache.default', $this->configValue('cache.default')],
            ['cache.prefix', $this->configValue('cache.prefix')],
            ['queue.default', $this->configValue('queue.default')],
            ['database.redis.options.prefix', $this->configValue('database.redis.options.prefix')],
            ['horizon.prefix', $this->configValue('horizon.prefix')],
        ]));

        $loaded = $this->block('Tabel permission', function (): void {
            $this->loadPermissionTables();
            $this->line(sprintf('guard %s: %d permission, %d role', $this->guard, $this->permissions->count(), $this->roles()->count()));
        });

        if ($loaded) {
            $this->permissionBlocks();
        }

        $this->block('Engine dan collation database', fn () => $this->databaseEngine());

        $this->block('Dicek manual di server', fn () => $this->listing([
            'Apakah Redis/cache dipakai bersama staging dan produksi: bandingkan prefix di atas dan REDIS_DB/REDIS_HOST kedua server.',
            'Langkah deploy yang sebenarnya dijalankan (repo ini tidak punya skrip deploy): migrate, permissions:sync-super-role, optimize, horizon:terminate.',
            'Supervisor/Horizon berjalan dan cron schedule:run terpasang.',
            'Sisa "Login sebagai" lama yang tidak bergantung sesi (cookie, log akses, berkas di storage): tidak tersimpan di database.',
            'Log akses dan isi Log Viewer: tidak dibaca perintah ini.',
        ]));

        return self::SUCCESS;
    }

    private function permissionBlocks(): void
    {
        $super = User::superAdminRoleName();

        $this->block('Role super dan jumlah pemegangnya', function () use ($super): void {
            $role = $this->roles()->firstWhere('name', $super);

            if ($role === null) {
                throw new DomainException("role {$super} tidak ada");
            }

            $holders = DB::table(config('permission.table_names.model_has_roles'))
                ->where($this->pivotKey('role'), $role->id)
                ->count();

            $this->line("{$super}: {$holders} user");
        });

        $this->block('Role selain role super yang memegang permission *:Role', fn () => $this->holdersTable(
            $this->permissions->filter(fn (string $name): bool => str_ends_with($name, ':Role')),
            exceptRoles: [$super],
            withUsers: false,
        ));

        $this->block('Pemegang View:Horizon, View:LogViewer, Download:LogViewer, Delete:LogViewer, Impersonate:User', function (): void {
            $rows = [];

            foreach (self::SENSITIVE as $name) {
                $ids = $this->permissions->filter(fn (string $permission): bool => $permission === $name)->keys();

                $rows[] = [
                    $name,
                    $ids->isEmpty() ? '(baris tidak ada)' : $this->joined($ids->flatMap(fn (int $id) => $this->roleHolders->get($id, collect()))),
                    $this->joined($ids->flatMap(fn (int $id) => $this->userHolders->get($id, collect()))),
                ];
            }

            $this->table(['Permission', 'Role', 'User (langsung)'], $rows);
        });

        $this->block('Jumlah permission usang (lihat permissions:prune-stale)', fn () => $this->line((string) PermissionCatalog::stale()->count()));

        $this->block('Baris Assign:% (yang benar Assign:BOD, bukan Assign:Bod)', function (): void {
            $known = collect(PermissionCatalog::known());
            $rows = $this->permissions
                ->filter(fn (string $name): bool => str_starts_with($name, RolePermissions::ASSIGN_PREFIX))
                ->sort()
                ->map(function (string $name, int $id) use ($known): array {
                    $sameLetters = $known->first(fn (string $knownName): bool => strcasecmp($knownName, $name) === 0);

                    return [
                        $name,
                        match (true) {
                            $sameLetters === $name => 'dikenal',
                            $sameLetters !== null => "USANG: salah huruf, kode mengecek {$sameLetters}",
                            default => 'USANG: tidak dikenal kode',
                        },
                        $this->joined($this->roleHolders->get($id, collect())),
                    ];
                })
                ->values()
                ->all();

            if ($rows === []) {
                $this->line('(tidak ada)');

                return;
            }

            $this->table(['Permission', 'Status', 'Role'], $rows);
        });

        $this->block('Role pemegang Assign:BOD dan *:ApprovalFlow', fn () => $this->holdersTable(
            $this->permissions->filter(fn (string $name): bool => $name === 'Assign:BOD' || str_ends_with($name, ':ApprovalFlow')),
            exceptRoles: [],
            withUsers: false,
        ));

        $this->block('Role selain PIC dan role super pemegang Create/Delete/DeleteAny:Company', fn () => $this->holdersTable(
            $this->permissions->filter(fn (string $name): bool => in_array($name, ['Create:Company', 'Delete:Company', 'DeleteAny:Company'], true)),
            exceptRoles: [SystemRole::Pic->value, $super],
            withUsers: true,
        ));

        $this->block('Pemegang ViewAny:Approver (rute API /master/approvers)', fn () => $this->holdersTable(
            $this->permissions->filter(fn (string $name): bool => $name === RolePermissions::VIEW_APPROVERS),
            exceptRoles: [],
            withUsers: true,
        ));
    }

    /**
     * Print a titled block. A block that cannot run says why (a DomainException carries the reason)
     * instead of failing the command.
     */
    private function block(string $title, Closure $body): bool
    {
        $this->newLine();
        $this->info("== {$title} ==");

        try {
            $body();

            return true;
        } catch (DomainException $exception) {
            $this->line('dilewati: '.$exception->getMessage());
        } catch (Throwable $exception) {
            // Not the message: a database error carries the host and the query.
            $this->line('dilewati: tidak bisa dibaca ('.class_basename($exception).')');
        }

        return false;
    }

    private function loadPermissionTables(): void
    {
        $tables = config('permission.table_names');

        foreach (['permissions', 'roles', 'role_has_permissions', 'model_has_permissions', 'model_has_roles'] as $table) {
            if (! Schema::hasTable($tables[$table])) {
                throw new DomainException("tabel {$tables[$table]} tidak ada");
            }
        }

        $this->guard = PermissionCatalog::guard();
        $permissionKey = $this->pivotKey('permission');

        $this->permissions = DB::table($tables['permissions'])->where('guard_name', $this->guard)->orderBy('name')->pluck('name', 'id');

        $this->roleHolders = DB::table($tables['role_has_permissions'].' as pivot')
            ->join($tables['roles'].' as roles', 'roles.id', '=', 'pivot.'.$this->pivotKey('role'))
            ->orderBy('roles.name')
            ->get(["pivot.{$permissionKey} as permission_id", 'roles.name'])
            ->groupBy('permission_id')
            ->map(fn (Collection $rows): Collection => $rows->pluck('name'));

        $user = new User;

        $this->userHolders = DB::table($tables['model_has_permissions'].' as pivot')
            ->join($user->getTable().' as users', 'users.id', '=', 'pivot.'.config('permission.column_names.model_morph_key'))
            ->where('pivot.model_type', $user->getMorphClass())
            ->orderBy('users.id')
            ->get(["pivot.{$permissionKey} as permission_id", 'users.id', 'users.name'])
            ->groupBy('permission_id')
            ->map(fn (Collection $rows): Collection => $rows->map(fn (object $row): string => "#{$row->id} {$row->name}"));
    }

    /**
     * @return Collection<int, object{id: int, name: string}>
     */
    private function roles(): Collection
    {
        return DB::table(config('permission.table_names.roles'))->where('guard_name', $this->guard)->orderBy('name')->get(['id', 'name']);
    }

    /**
     * One row per permission that somebody holds.
     *
     * @param  Collection<int, string>  $permissions  id => name
     * @param  list<string>  $exceptRoles
     */
    private function holdersTable(Collection $permissions, array $exceptRoles, bool $withUsers): void
    {
        $rows = [];

        foreach ($permissions as $id => $name) {
            $roles = $this->roleHolders->get($id, collect())->reject(fn (string $role): bool => in_array($role, $exceptRoles, true));
            $users = $withUsers ? $this->userHolders->get($id, collect()) : collect();

            if ($roles->isNotEmpty() || $users->isNotEmpty()) {
                $rows[] = $withUsers ? [$name, $this->joined($roles), $this->joined($users)] : [$name, $this->joined($roles)];
            }
        }

        if ($rows === []) {
            $this->line('(tidak ada)');

            return;
        }

        $this->table($withUsers ? ['Permission', 'Role', 'User (langsung)'] : ['Permission', 'Role'], $rows);
    }

    private function databaseEngine(): void
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new DomainException("driver {$driver} tidak punya engine dan collation tabel");
        }

        $server = $connection->selectOne('select @@version as version, @@character_set_database as charset, @@collation_database as collation');
        $this->line("driver {$driver}, versi {$server->version}, charset {$server->charset}, collation {$server->collation}");

        $tables = array_values(array_intersect_key(config('permission.table_names'), array_flip(['permissions', 'roles'])));
        $rows = $connection->table('information_schema.tables')
            ->where('table_schema', $connection->getDatabaseName())
            ->whereIn('table_name', $tables)
            ->get(['table_name as name', 'engine as engine', 'table_collation as collation']);

        $this->table(['Tabel', 'Engine', 'Collation'], $rows->map(fn (object $row): array => [$row->name, $row->engine, $row->collation])->all());

        $column = $connection->table('information_schema.columns')
            ->where('table_schema', $connection->getDatabaseName())
            ->where('table_name', config('permission.table_names.permissions'))
            ->where('column_name', 'name')
            ->value('collation_name');

        $this->line('permissions.name: '.($column ?? '-').' (collation *_ci menyamakan Assign:Bod dengan Assign:BOD)');
    }

    private function pivotKey(string $of): string
    {
        return config("permission.column_names.{$of}_pivot_key") ?? "{$of}_id";
    }

    private function configValue(string $key): string
    {
        $value = config($key);

        return is_scalar($value) && $value !== '' ? (string) $value : '(kosong)';
    }

    /**
     * @param  Collection<int, string>  $values
     */
    private function joined(Collection $values): string
    {
        return $values->isEmpty() ? '-' : $values->unique()->implode(', ');
    }

    /**
     * @param  list<string>  $lines
     */
    private function listing(array $lines): void
    {
        foreach ($lines as $line) {
            $this->line("- {$line}");
        }
    }
}
