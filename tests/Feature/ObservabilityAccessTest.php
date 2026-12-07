<?php

namespace Tests\Feature;

use App\Enums\DataScope;
use App\Http\Middleware\RefuseDeactivatedAccount;
use App\Models\Company;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ObservabilityAccess;
use App\Support\RolePermissions;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Opcodes\LogViewer\Http\Middleware\AuthorizeLogViewer;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Horizon and the Log Viewer need both the platform owner's reach and the permission from the Roles
 * page. The Superadmin role holds every permission after migrate or seed, as set up here.
 */
class ObservabilityAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSIONS = ['View:Horizon', 'View:LogViewer', 'Download:LogViewer', 'Delete:LogViewer'];

    /** The page and one API route of each tool. Only routes that answer without Redis are listed. */
    private const UI_AND_API_ROUTES = ['/horizon', '/log-viewer', '/log-viewer/api/folders', '/log-viewer/api/files'];

    private const HORIZON_API_ROUTES = ['/horizon/api/stats', '/horizon/api/jobs/pending', '/horizon/api/masters'];

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['Superadmin', 'Admin', 'BOD'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        RolePermissions::syncDefaults(Role::findByName('Superadmin'));
    }

    public function test_guests_cannot_access_horizon_or_log_viewer(): void
    {
        $this->assertFalse(ObservabilityAccess::allowed(null));
        $this->assertFalse(ObservabilityAccess::canViewHorizon(null));
        $this->assertFalse(ObservabilityAccess::canViewLogViewer(null));
        $this->assertSame('horizon', config('horizon.path'));
        $this->assertSame('log-viewer', config('log-viewer.route_path'));
        $this->assertTrue(Gate::has('viewLogViewer'));
        $this->assertTrue(Gate::has('viewHorizon'));

        $this->get('/horizon')->assertForbidden();
        $this->get('/log-viewer')->assertForbidden();
    }

    public function test_the_permissions_are_offered_on_the_roles_page_with_indonesian_labels(): void
    {
        $this->assertSame(self::PERMISSIONS, array_keys(ObservabilityAccess::shieldPermissions()));

        $this->assertSame([], array_values(array_diff(self::PERMISSIONS, array_keys(FilamentShield::getCustomPermissions()))));

        $labels = config('filament-shield.custom_permissions');

        $this->assertSame('Lihat Horizon (termasuk retry job)', $labels['View:Horizon']);
        $this->assertSame('Lihat Log Viewer', $labels['View:LogViewer']);
        $this->assertSame('Unduh file log', $labels['Download:LogViewer']);
        $this->assertSame('Hapus file log', $labels['Delete:LogViewer']);
    }

    public function test_only_the_superadmin_role_holds_the_permissions_by_default(): void
    {
        foreach (RolePermissions::defaults() as $role => $permissions) {
            $this->assertSame([], array_values(array_intersect(self::PERMISSIONS, $permissions)), $role);
        }

        $this->assertSame([], array_values(array_diff(self::PERMISSIONS, Role::findByName('Superadmin')->permissions()->pluck('name')->all())));
    }

    public function test_the_superadmin_with_the_permissions_can_open_both(): void
    {
        $superadmin = $this->makeUser('Superadmin');

        $this->assertTrue(ObservabilityAccess::allowed($superadmin));
        $this->assertTrue(ObservabilityAccess::canViewHorizon($superadmin));
        $this->assertTrue(ObservabilityAccess::canViewLogViewer($superadmin));
        $this->assertTrue(ObservabilityAccess::canDownloadLogs($superadmin));
        $this->assertTrue(ObservabilityAccess::canDeleteLogs($superadmin));
        $this->actingAs($superadmin)->get('/horizon')->assertOk();
        $this->actingAs($superadmin)->get('/log-viewer')->assertOk();
    }

    public function test_a_log_only_account_is_refused_on_horizon(): void
    {
        Role::findByName('Superadmin')->syncPermissions(['View:LogViewer']);
        $logsOnly = $this->makeUser('Superadmin');

        $this->assertTrue(ObservabilityAccess::allowed($logsOnly));
        $this->assertFalse(ObservabilityAccess::canViewHorizon($logsOnly));
        $this->assertTrue(ObservabilityAccess::canViewLogViewer($logsOnly));
        $this->actingAs($logsOnly)->get('/horizon')->assertForbidden();
        $this->actingAs($logsOnly)->get('/log-viewer')->assertOk();
    }

    public function test_a_horizon_only_account_does_not_get_the_log_viewer_link_or_log_actions(): void
    {
        Role::findByName('Superadmin')->syncPermissions(['View:Horizon', 'Download:LogViewer', 'Delete:LogViewer']);
        $horizonOnly = $this->makeUser('Superadmin');

        $this->assertTrue(ObservabilityAccess::canViewHorizon($horizonOnly));
        $this->assertFalse(ObservabilityAccess::canViewLogViewer($horizonOnly));
        $this->actingAs($horizonOnly)->get('/horizon')->assertOk();
    }

    public function test_full_reach_without_the_permission_is_refused(): void
    {
        Role::findByName('Superadmin')->syncPermissions([]);
        $superadmin = $this->makeUser('Superadmin');

        $this->assertFalse(ObservabilityAccess::allowed($superadmin));
        $this->actingAs($superadmin)->get('/horizon')->assertForbidden();
    }

    public function test_the_permission_without_full_reach_is_refused(): void
    {
        // "Semua" of a client Admin is every company of their Klien, not the platform: Horizon and the
        // Log Viewer show every client's data.
        $clientAdmin = $this->makeUser('Admin', DataScope::All);
        $companyAdmin = $this->makeUser('Admin', DataScope::Companies, [Company::create(['name' => 'CV Top', 'code' => 'TOP', 'is_active' => true])->id]);
        $bodWithFullAccess = $this->makeUser('BOD', DataScope::All);

        foreach ([$clientAdmin, $companyAdmin, $bodWithFullAccess] as $user) {
            $user->givePermissionTo(self::PERMISSIONS);

            $this->assertTrue($user->checkPermissionTo('View:Horizon'));
            $this->assertFalse(ObservabilityAccess::allowed($user));
            $this->assertFalse(ObservabilityAccess::canDownloadLogs($user));
            $this->assertFalse(ObservabilityAccess::canDeleteLogs($user));

            foreach (['viewHorizon', 'viewLogViewer', 'downloadLogFile', 'downloadLogFolder', 'deleteLogFile', 'deleteLogFolder'] as $ability) {
                $this->assertFalse(Gate::forUser($user)->allows($ability), $ability);
            }

            $this->actingAs($user)->get('/horizon')->assertForbidden();
            $this->actingAs($user)->get('/log-viewer')->assertForbidden();
        }
    }

    public function test_download_and_delete_need_the_view_permission_too(): void
    {
        $role = Role::findByName('Superadmin');
        $superadmin = $this->makeUser('Superadmin');

        $role->syncPermissions(['Download:LogViewer', 'Delete:LogViewer']);
        $this->assertFalse(ObservabilityAccess::canDownloadLogs($superadmin->fresh()));
        $this->assertFalse(ObservabilityAccess::canDeleteLogs($superadmin->fresh()));

        $role->syncPermissions(['View:LogViewer']);
        $this->assertFalse(ObservabilityAccess::canDownloadLogs($superadmin->fresh()));
        $this->assertFalse(ObservabilityAccess::canDeleteLogs($superadmin->fresh()));

        $role->syncPermissions(['View:LogViewer', 'Download:LogViewer']);
        $this->assertTrue(ObservabilityAccess::canDownloadLogs($superadmin->fresh()));
        $this->assertFalse(ObservabilityAccess::canDeleteLogs($superadmin->fresh()));

        $role->syncPermissions(['View:LogViewer', 'Delete:LogViewer']);
        $this->assertFalse(ObservabilityAccess::canDownloadLogs($superadmin->fresh()));
        $this->assertTrue(ObservabilityAccess::canDeleteLogs($superadmin->fresh()));
    }

    public function test_both_tools_check_the_account_before_their_own_authorization(): void
    {
        $this->assertSame(['web', RefuseDeactivatedAccount::class], config('horizon.middleware'));

        foreach (['middleware', 'api_middleware'] as $key) {
            $this->assertSame(['web', RefuseDeactivatedAccount::class, AuthorizeLogViewer::class], config("log-viewer.{$key}"), $key);
        }
    }

    public function test_a_session_of_an_account_switched_off_after_login_is_refused_everywhere(): void
    {
        $superadmin = $this->makeUser('Superadmin');

        foreach (self::UI_AND_API_ROUTES as $route) {
            $this->actingAs($superadmin)->get($route, ['Accept' => 'application/json'])->assertOk();
        }

        // The session stays; the next request loads the account as it now is.
        User::query()->whereKey($superadmin->id)->update(['is_active' => false]);
        $switchedOff = $superadmin->fresh();

        $this->assertTrue($switchedOff->isPlatformAdmin());
        $this->assertTrue(Gate::forUser($switchedOff)->allows('anything-at-all'), 'Gate::before still lets the Superadmin role through.');
        $this->assertFalse(ObservabilityAccess::allowed($switchedOff));
        $this->assertFalse(ObservabilityAccess::canDownloadLogs($switchedOff));
        $this->assertFalse(ObservabilityAccess::canDeleteLogs($switchedOff));

        foreach ([...self::UI_AND_API_ROUTES, ...self::HORIZON_API_ROUTES] as $route) {
            $this->actingAs($switchedOff)->get($route, ['Accept' => 'application/json'])->assertForbidden();
        }

        $this->actingAs($switchedOff)->delete('/log-viewer/api/files/laravel.log', [], ['Accept' => 'application/json'])->assertForbidden();
        $this->actingAs($switchedOff)->post('/horizon/api/jobs/retry/1', [], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_a_session_of_an_account_whose_klien_was_switched_off_is_refused(): void
    {
        $tenant = Tenant::create(['name' => 'Klien Lama', 'code' => 'LAMA', 'is_active' => true]);
        $account = $this->makeUser('Superadmin');
        User::query()->whereKey($account->id)->update(['tenant_id' => $tenant->id]);

        $this->actingAs($account->fresh())->get('/log-viewer')->assertOk();

        $tenant->update(['is_active' => false]);

        foreach ([...self::UI_AND_API_ROUTES, ...self::HORIZON_API_ROUTES] as $route) {
            $this->actingAs($account->fresh())->get($route, ['Accept' => 'application/json'])->assertForbidden();
        }
    }

    public function test_the_log_viewer_api_answers_from_any_host_through_the_web_session(): void
    {
        $this->assertContains('web', config('log-viewer.api_middleware'));
        $this->assertNotSame('panel.other-host.test', parse_url((string) config('app.url'), PHP_URL_HOST));

        $this->actingAs($this->makeUser('Superadmin'))
            ->get('http://panel.other-host.test/log-viewer/api/folders', ['Accept' => 'application/json', 'Referer' => 'http://panel.other-host.test/log-viewer'])
            ->assertOk();

        $this->actingAs($this->makeUser('Admin', DataScope::All))
            ->get('http://panel.other-host.test/log-viewer/api/folders', ['Accept' => 'application/json', 'Referer' => 'http://panel.other-host.test/log-viewer'])
            ->assertForbidden();
    }

    public function test_links_are_not_in_a_navigation_group(): void
    {
        $items = ObservabilityAccess::filamentNavigationItems();

        $this->assertSame(['Horizon', 'Log Viewer'], array_map(fn ($item): string => $item->getLabel(), $items));
        $this->assertNull($items[0]->getGroup());
        $this->assertNull($items[1]->getGroup());
        $this->assertStringEndsWith('/horizon', $items[0]->getUrl());
        $this->assertStringEndsWith('/log-viewer', $items[1]->getUrl());
    }

    public function test_the_sidebar_footer_shows_the_links_to_allowed_users_only(): void
    {
        $this->actingAs($this->makeUser('Superadmin'))->get('/admin')
            ->assertOk()
            ->assertSee(url('/horizon'), false)
            ->assertSee(url('/log-viewer'), false)
            ->assertDontSee('Observability');

        $admin = $this->makeUser('Admin', DataScope::All);
        $admin->givePermissionTo(self::PERMISSIONS);

        $this->actingAs($admin)->get('/admin')
            ->assertOk()
            ->assertDontSee(url('/horizon'), false)
            ->assertDontSee(url('/log-viewer'), false);

        Role::findByName('Superadmin')->syncPermissions(['View:LogViewer']);

        $this->actingAs($this->makeUser('Superadmin'))->get('/admin')
            ->assertOk()
            ->assertDontSee(url('/horizon'), false)
            ->assertSee(url('/log-viewer'), false);
    }

    public function test_saving_the_superadmin_role_on_the_roles_page_keeps_the_permissions(): void
    {
        $role = Role::findByName('Superadmin');
        $this->actingAs($this->makeUser('Superadmin'));

        Livewire::test(EditRole::class, ['record' => $role->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([], array_values(array_diff(self::PERMISSIONS, $role->permissions()->pluck('name')->all())));
    }

    /**
     * @param  list<int>  $companyIds
     */
    private function makeUser(string $role, DataScope $scope = DataScope::Own, array $companyIds = []): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user->grantDataAccess($scope, companyIds: $companyIds);
    }
}
