<?php

namespace Tests\Feature;

use App\Filament\Pages\PengaturanSistem;
use App\Filament\Resources\CompanyLocationResource;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PengaturanSistemTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate($role, 'web'));

        return $user;
    }

    public function test_superadmin_sets_the_google_maps_key_from_the_panel(): void
    {
        config(['services.google.maps_key' => 'env-key']);
        $this->actingAs($this->userWithRole('Superadmin'));

        Livewire::test(PengaturanSistem::class)
            ->fillForm(['google_maps_api_key' => '  panel-key  '])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->assertSame('panel-key', AppSetting::googleMapsApiKey(), 'The panel key wins over .env.');
        $this->assertNotSame('panel-key', DB::table('app_settings')->value('value'), 'The key is stored encrypted.');

        $this->get(CompanyLocationResource::getUrl('create'))
            ->assertOk()
            ->assertSee('panel-key', escape: false)
            ->assertDontSee('env-key', escape: false);
    }

    public function test_clearing_the_key_falls_back_to_env_then_openstreetmap(): void
    {
        $this->actingAs($this->userWithRole('Superadmin'));
        AppSetting::put(AppSetting::GOOGLE_MAPS_API_KEY, 'panel-key');

        Livewire::test(PengaturanSistem::class)
            ->assertSet('data.google_maps_api_key', 'panel-key')
            ->fillForm(['google_maps_api_key' => ''])
            ->call('save');

        $this->assertDatabaseCount('app_settings', 0);

        config(['services.google.maps_key' => 'env-key']);
        $this->assertSame('env-key', AppSetting::googleMapsApiKey());

        config(['services.google.maps_key' => '']);
        $this->assertNull(AppSetting::googleMapsApiKey());
    }

    public function test_the_key_test_page_needs_the_same_permission_and_never_carries_the_key(): void
    {
        $this->actingAs($this->userWithRole('Admin'));
        $this->get(route('google-maps-check'))->assertForbidden();

        $this->actingAs($this->userWithRole('Superadmin'));
        $this->get(route('google-maps-check'))
            ->assertOk()
            ->assertSee('ontime-maps-check', escape: false)
            ->assertSee('maps.googleapis.com/maps/api/js', escape: false);

        $this->get(PengaturanSistem::getUrl())
            ->assertOk()
            ->assertSee('Tes Koneksi')
            ->assertSee('pengaturan-sistem\/tes-google-maps', escape: false);
    }

    public function test_the_page_follows_its_permission(): void
    {
        $admin = $this->userWithRole('Admin');
        $this->actingAs($admin);

        $this->assertFalse(PengaturanSistem::canAccess(), 'Admin does not get it by default: the key applies to every client.');
        $this->get(PengaturanSistem::getUrl())->assertForbidden();

        Role::findByName('Admin', 'web')->givePermissionTo(Permission::findOrCreate('View:PengaturanSistem', 'web'));
        $admin->unsetRelation('roles')->unsetRelation('permissions');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertTrue(PengaturanSistem::canAccess());
    }
}
