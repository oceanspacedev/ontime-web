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

    private const SHARED = ['ViewAny:Employee', 'View:LaporanAbsensi', 'ViewAny:Holiday', 'ViewAny:User', 'Create:Company'];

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
        $this->signInThroughCore('sso@example.com', ['ViewAny:Employee', 'CoreOnly:Thing', 'Assign:PeranBaru', 'Kelola:Tenant', ...self::LOCAL_ONLY]);

        $user = User::query()->where('email', 'sso@example.com')->firstOrFail();

        $this->assertAuthenticatedAs($user);
        $this->assertEqualsCanonicalizing(['ViewAny:Employee', 'CoreOnly:Thing'], $user->getDirectPermissions()->pluck('name')->all());
        $this->assertSame([], Permission::query()->whereIn('name', ['Assign:PeranBaru', 'Kelola:Tenant'])->pluck('name')->all(), 'Core does not create them either.');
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
