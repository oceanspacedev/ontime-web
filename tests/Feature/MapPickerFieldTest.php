<?php

namespace Tests\Feature;

use App\Filament\Resources\CompanyLocationResource;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MapPickerFieldTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $superadmin = User::factory()->create();
        $superadmin->assignRole('Superadmin');

        $this->actingAs($superadmin);
    }

    public function test_picker_uses_google_maps_when_a_key_is_set(): void
    {
        config(['services.google.maps_key' => 'test-google-key']);

        $this->get(CompanyLocationResource::getUrl('create'))
            ->assertOk()
            ->assertSee('maps.googleapis.com/maps/api/js', escape: false)
            ->assertSee('test-google-key', escape: false)
            // OpenStreetMap stays loaded for the fallback when Google refuses the key.
            ->assertSee('tile.openstreetmap.org', escape: false);
    }

    public function test_picker_stays_on_openstreetmap_without_a_key(): void
    {
        config(['services.google.maps_key' => '']);

        $this->get(CompanyLocationResource::getUrl('create'))
            ->assertOk()
            ->assertSee('tile.openstreetmap.org', escape: false)
            ->assertSee('googleMapsKey: null', escape: false)
            ->assertDontSee('test-google-key', escape: false);
    }
}
