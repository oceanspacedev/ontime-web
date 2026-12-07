<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\RolePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Permissions that open the platform or hand out access are managed in this application only: Core
 * SSO neither learns their names nor grants or revokes them.
 */
class CoreSsoLocalPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private const LOCAL_ONLY = [
        'View:Horizon', 'View:LogViewer', 'Download:LogViewer', 'Delete:LogViewer',
        'Impersonate:User', 'ManageAccess:User',
        'ViewAny:Role', 'Update:Role', 'Delete:Role',
        'Assign:Admin', 'Assign:BOD', 'Assign:Koordinator',
        'ViewAny:Tenant', 'Create:Tenant',
    ];

    private const SHARED = ['ViewAny:Employee', 'View:LaporanAbsensi', 'ViewAny:Holiday', 'ViewAny:User', 'Create:Company', 'ViewAny:Approver'];

    /** Rows an older deploy left behind: the Roles page no longer offers them and no code checks them. */
    private const NO_LONGER_OFFERED = ['Restore:Employee', 'ForceDeleteAny:Company', 'Reorder:Shift', 'Replicate:User', 'Update:Approver', 'DeleteAny:Approver'];

    /** Laravel and policy ability names, gate names, and names no code of this application knows. */
    private const OUTSIDE_THE_CATALOG = [
        'viewAny', 'view', 'create', 'update', 'delete', 'restore', 'forceDelete', 'impersonate',
        'viewHorizon', 'viewLogViewer', 'downloadLogFile', 'deleteLogFile',
        'CoreOnly:Thing', 'view_any_activity', 'viewany:employee', 'ViewAny:Employee ', '*',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_the_list_of_locally_managed_permissions(): void
    {
        foreach (self::LOCAL_ONLY as $name) {
            $this->assertTrue(RolePermissions::managedLocallyOnly($name), $name);
        }

        foreach (self::SHARED as $name) {
            $this->assertFalse(RolePermissions::managedLocallyOnly($name), $name);
        }
    }

    public function test_core_cannot_grant_locally_managed_permissions_at_sign_in(): void
    {
        $this->signInThroughCore('sso@example.com', ['ViewAny:Employee', 'Assign:PeranBaru', 'Kelola:Tenant', ...self::LOCAL_ONLY]);

        $user = User::query()->where('email', 'sso@example.com')->firstOrFail();

        $this->assertAuthenticatedAs($user);
        $this->assertSame(['ViewAny:Employee'], $user->getDirectPermissions()->pluck('name')->all());
        $this->assertSame([], Permission::query()->whereIn('name', ['Assign:PeranBaru', 'Kelola:Tenant'])->pluck('name')->all(), 'Core does not create them either.');
    }

    public function test_the_catalog_shared_with_core(): void
    {
        $shared = RolePermissions::sharedWithCore();

        $this->assertSame([], array_values(array_diff(self::SHARED, $shared)));
        $this->assertSame([], array_values(array_intersect(self::LOCAL_ONLY, $shared)));
        $this->assertSame([], array_values(array_filter($shared, RolePermissions::managedLocallyOnly(...))));
        $this->assertSame([], array_values(array_diff($shared, RolePermissions::all())));
        $this->assertSame([], array_values(array_intersect(self::OUTSIDE_THE_CATALOG, $shared)));
    }

    public function test_core_can_grant_only_names_of_the_shared_catalog_at_sign_in(): void
    {
        $this->signInThroughCore('sso@example.com', [...self::SHARED, ...self::OUTSIDE_THE_CATALOG, 42, null, ['ViewAny:Shift']]);

        $user = User::query()->where('email', 'sso@example.com')->firstOrFail();

        $this->assertAuthenticatedAs($user);
        $this->assertEqualsCanonicalizing(self::SHARED, $user->getDirectPermissions()->pluck('name')->all());
        $this->assertSame(0, Permission::query()->whereIn('name', self::OUTSIDE_THE_CATALOG)->count(), 'Names outside the catalog are not created.');

        // Spatie answers a policy ability from a permission of the same name before the policy runs.
        $other = User::factory()->create();

        foreach (['update', 'delete', 'impersonate'] as $ability) {
            $this->assertFalse($user->can($ability, $other), $ability);
        }

        foreach (['viewHorizon', 'viewLogViewer', 'deleteLogFile'] as $ability) {
            $this->assertFalse($user->can($ability), $ability);
        }
    }

    public function test_a_leftover_row_outside_the_catalog_is_neither_granted_nor_sent(): void
    {
        // Rows created before the catalog was enforced (an older sign-in, or by hand).
        foreach (self::OUTSIDE_THE_CATALOG as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $this->signInThroughCore('sso@example.com', ['ViewAny:Employee', ...self::OUTSIDE_THE_CATALOG]);

        $user = User::query()->where('email', 'sso@example.com')->firstOrFail();
        $this->assertSame(['ViewAny:Employee'], $user->getDirectPermissions()->pluck('name')->all());

        config(['core.base_url' => 'https://core.test', 'core.service_token' => 'service-token', 'core.system_code' => 'ontime']);
        Http::preventStrayRequests();
        Http::fake(['core.test/*' => Http::response(['synced' => 1])]);

        $this->artisan('core:sync-permissions')->assertSuccessful();

        Http::assertSent(function (Request $request): bool {
            $sent = array_column($request['permissions'], 'permission');

            $this->assertContains('ViewAny:Employee', $sent);
            $this->assertSame([], array_values(array_intersect(self::OUTSIDE_THE_CATALOG, $sent)));
            $this->assertSame([], array_values(array_diff($sent, RolePermissions::sharedWithCore())));

            return true;
        });
    }

    public function test_names_the_roles_page_no_longer_offers_are_neither_sent_to_core_nor_taken_from_it(): void
    {
        foreach ([...self::NO_LONGER_OFFERED, 'ViewAny:Tenant', 'DeleteAny:Role'] as $name) {
            $this->assertTrue(RolePermissions::noLongerOffered($name), $name);
        }

        foreach ([...self::SHARED, 'CoreOnly:Thing', 'Assign:Approver', 'View:Horizon', 'Delete:Role', 'view_any_activity'] as $name) {
            $this->assertFalse(RolePermissions::noLongerOffered($name), $name);
        }

        // Not created and not granted at sign-in.
        $this->signInThroughCore('sso@example.com', ['ViewAny:Employee', 'ViewAny:Approver', ...self::NO_LONGER_OFFERED]);

        $user = User::query()->where('email', 'sso@example.com')->firstOrFail();
        $this->assertEqualsCanonicalizing(['ViewAny:Employee', 'ViewAny:Approver'], $user->getDirectPermissions()->pluck('name')->all());
        $this->assertSame(0, Permission::query()->whereIn('name', self::NO_LONGER_OFFERED)->count());

        // Leftover rows are not sent.
        config(['core.base_url' => 'https://core.test', 'core.service_token' => 'service-token', 'core.system_code' => 'ontime']);
        Http::preventStrayRequests();
        Http::fake(['core.test/*' => Http::response(['synced' => 2])]);

        foreach ([...self::NO_LONGER_OFFERED, 'ViewAny:Tenant'] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $this->artisan('core:sync-permissions')->assertSuccessful();

        Http::assertSent(function (Request $request): bool {
            $sent = array_column($request['permissions'], 'permission');

            $this->assertContains('ViewAny:Employee', $sent);
            $this->assertContains('ViewAny:Approver', $sent);
            $this->assertSame([], array_values(array_intersect([...self::NO_LONGER_OFFERED, 'ViewAny:Tenant'], $sent)));
            $this->assertSame([], array_values(array_filter($sent, RolePermissions::noLongerOffered(...))));

            return true;
        });
    }

    public function test_core_cannot_revoke_locally_managed_permissions_at_sign_in(): void
    {
        Role::findOrCreate('Employee', 'web');
        $user = User::factory()->create(['email' => 'sso@example.com']);
        $user->assignRole('Employee');

        foreach (['View:LogViewer', 'ManageAccess:User', 'ViewAny:Shift'] as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }

        $this->signInThroughCore('sso@example.com', ['ViewAny:Employee']);

        $this->assertEqualsCanonicalizing(
            ['ViewAny:Employee', 'View:LogViewer', 'ManageAccess:User'],
            $user->fresh()->getDirectPermissions()->pluck('name')->all(),
            'What Core manages follows Core; what is managed here stays.',
        );
    }

    public function test_locally_managed_permissions_are_not_sent_to_core(): void
    {
        config(['core.base_url' => 'https://core.test', 'core.service_token' => 'service-token', 'core.system_code' => 'ontime']);
        Http::preventStrayRequests();
        Http::fake(['core.test/*' => Http::response(['synced' => 5])]);

        foreach ([...self::LOCAL_ONLY, ...self::SHARED] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $this->artisan('core:sync-permissions')->assertSuccessful();

        Http::assertSent(function (Request $request): bool {
            $sent = array_column($request['permissions'], 'permission');

            $this->assertSame('https://core.test/api/systems/ontime/permissions', $request->url());
            $this->assertSame([], array_values(array_intersect(self::LOCAL_ONLY, $sent)));
            $this->assertSame([], array_values(array_filter($sent, RolePermissions::managedLocallyOnly(...))));
            $this->assertSame([], array_values(array_diff(self::SHARED, $sent)));
            $this->assertIsList($request['permissions']);

            return true;
        });
    }

    /**
     * @param  list<string>  $permissions
     */
    private function signInThroughCore(string $email, array $permissions): void
    {
        $ssoUser = (new SocialiteUser)->setRaw(['email' => $email, 'name' => 'Akun SSO', 'permissions' => $permissions]);

        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andReturn($ssoUser);
        Socialite::shouldReceive('driver')->with('core')->andReturn($provider);

        $this->get('/auth/callback')->assertRedirect();
    }
}
