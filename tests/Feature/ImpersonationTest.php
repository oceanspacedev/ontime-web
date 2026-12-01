<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use App\Services\ImpersonationService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ImpersonationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    private function userWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    public function test_superadmin_can_login_as_another_account_from_user_management(): void
    {
        Log::spy();

        $superadmin = $this->userWithRole('Superadmin');
        $approver = $this->userWithRole('Approver');

        $this->actingAs($superadmin);

        Livewire::test(ListUsers::class)
            ->assertTableActionVisible('impersonate', $approver)
            ->callTableAction('impersonate', $approver)
            ->assertRedirect();

        $this->assertTrue(auth()->user()->is($approver));
        $this->assertSame($superadmin->id, session(ImpersonationService::SESSION_KEY));

        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'mulai login sebagai')
                && $context['impersonator_id'] === $superadmin->id
                && $context['target_id'] === $approver->id)
            ->once();
    }

    public function test_action_is_hidden_for_own_account_and_other_superadmins(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        $otherSuperadmin = $this->userWithRole('Superadmin');

        $this->actingAs($superadmin);

        Livewire::test(ListUsers::class)
            ->assertTableActionHidden('impersonate', $otherSuperadmin);

        $service = app(ImpersonationService::class);

        $this->assertFalse($service->canImpersonate($superadmin, $superadmin));
        $this->assertFalse($service->canImpersonate($superadmin, $otherSuperadmin));
    }

    public function test_only_superadmin_may_impersonate(): void
    {
        $admin = $this->userWithRole('Admin');
        $employee = $this->userWithRole('Employee');

        $this->actingAs($admin);

        $service = app(ImpersonationService::class);

        $this->assertFalse($service->canImpersonate($admin, $employee));

        try {
            $service->start($admin, $employee);
            $this->fail('A non-Superadmin started impersonating.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertTrue(auth()->user()->is($admin));
        $this->assertFalse(session()->has(ImpersonationService::SESSION_KEY));
    }

    public function test_inactive_account_cannot_be_impersonated(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        $inactive = $this->userWithRole('Employee', ['is_active' => false]);

        $this->assertFalse(app(ImpersonationService::class)->canImpersonate($superadmin, $inactive));
    }

    public function test_cannot_impersonate_again_while_impersonating(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        $approver = $this->userWithRole('Approver');
        $employee = $this->userWithRole('Employee');

        $this->actingAs($superadmin);
        $service = app(ImpersonationService::class);
        $service->start($superadmin, $approver);

        $this->assertFalse($service->canImpersonate($superadmin, $employee));
    }

    public function test_leaving_returns_to_the_superadmin_account(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        $approver = $this->userWithRole('Approver');

        $this->actingAs($approver)
            ->withSession([ImpersonationService::SESSION_KEY => $superadmin->id])
            ->post(route('impersonate.leave'))
            ->assertRedirect(route('filament.admin.resources.users.index'))
            ->assertSessionMissing(ImpersonationService::SESSION_KEY);

        $this->assertAuthenticatedAs($superadmin);
    }

    public function test_leaving_signs_out_when_the_impersonator_is_no_longer_superadmin(): void
    {
        $former = $this->userWithRole('Admin');
        $approver = $this->userWithRole('Approver');

        $this->actingAs($approver)
            ->withSession([ImpersonationService::SESSION_KEY => $former->id])
            ->post(route('impersonate.leave'))
            ->assertRedirect(filament()->getDefaultPanel()->getLoginUrl());

        $this->assertGuest();
    }

    public function test_guest_never_gets_the_superadmin_account_back(): void
    {
        $superadmin = $this->userWithRole('Superadmin');

        $this->withSession([ImpersonationService::SESSION_KEY => $superadmin->id])
            ->post(route('impersonate.leave'))
            ->assertRedirect(filament()->getDefaultPanel()->getLoginUrl())
            ->assertSessionMissing(ImpersonationService::SESSION_KEY);

        $this->assertGuest();
    }

    public function test_leaving_without_impersonating_changes_nothing(): void
    {
        $approver = $this->userWithRole('Approver');

        $this->actingAs($approver)
            ->post(route('impersonate.leave'))
            ->assertRedirect(filament()->getDefaultPanel()->getUrl());

        $this->assertAuthenticatedAs($approver);
    }

    public function test_panel_shows_banner_and_skips_web_push_while_impersonating(): void
    {
        config(['services.onesignal.web_app_id' => 'test-app-id']);

        $superadmin = $this->userWithRole('Superadmin', ['name' => 'Admin Pusat']);
        $approver = $this->userWithRole('Approver', ['name' => 'Rina Approver']);

        $this->actingAs($approver)
            ->withSession([ImpersonationService::SESSION_KEY => $superadmin->id])
            ->get(filament()->getDefaultPanel()->getUrl())
            ->assertOk()
            ->assertSee('Kembali ke akun saya')
            ->assertSee('Admin Pusat')
            ->assertDontSee('OneSignalSDK');
    }

    public function test_panel_has_no_banner_without_impersonation(): void
    {
        $approver = $this->userWithRole('Approver');

        $this->actingAs($approver)
            ->get(filament()->getDefaultPanel()->getUrl())
            ->assertOk()
            ->assertDontSee('Kembali ke akun saya');
    }
}
