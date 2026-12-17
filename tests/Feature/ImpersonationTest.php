<?php

namespace Tests\Feature;

use App\Enums\DataScope;
use App\Filament\Pages\AbsenHariIni;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Widgets\PresensiWidget;
use App\Http\Middleware\EndLegacyImpersonationSession;
use App\Models\Attendance;
use App\Models\Company;
use App\Models\Division;
use App\Models\Employee;
use App\Models\JobLevel;
use App\Models\JobTitle;
use App\Models\Tenant;
use App\Models\User;
use App\Support\AuditedImpersonateManager;
use App\Support\RolePermissions;
use App\Support\SelfieUploadToken;
use Database\Seeders\RoleSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Once;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use Mockery\Matcher\Closure as ClosureMatcher;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use STS\FilamentImpersonate\Actions\Impersonate;
use STS\FilamentImpersonate\Events\LeaveImpersonation;
use STS\FilamentImpersonate\Facades\Impersonation;
use Tests\TestCase;

/**
 * "Masuk sebagai" (stechstudio/filament-impersonate) is for holders of "Impersonate:User", by default the
 * Superadmin only. A Superadmin is never a target. Anyone else only enters accounts of their own Klien
 * whose data reach and permissions do not exceed their own.
 */
class ImpersonationTest extends TestCase
{
    use RefreshDatabase;

    private const BLOCKED = 'Presensi tidak bisa dilakukan saat masuk sebagai akun lain.';

    private Tenant $tenant;

    private Company $companyA;

    private Company $companyB;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RoleSeeder::class);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        // Local runs may use APP_LOCALE=en; the texts under test are the production ones.
        app()->setLocale('id');

        $this->tenant = Tenant::factory()->create();
        $this->companyA = Company::create(['tenant_id' => $this->tenant->id, 'name' => 'PT A', 'code' => 'A', 'is_active' => true]);
        $this->companyB = Company::create(['tenant_id' => $this->tenant->id, 'name' => 'PT B', 'code' => 'B', 'is_active' => true]);
    }

    // ── Permission ──────────────────────────────────────────────────────────

    public function test_permission_is_offered_on_the_roles_page_and_stays_local(): void
    {
        $this->assertSame('Impersonate:User', RolePermissions::IMPERSONATE);
        $this->assertSame('Masuk sebagai akun lain', RolePermissions::customPermissions()[RolePermissions::IMPERSONATE]);
        $this->assertSame('Masuk sebagai akun lain', config('filament-shield.custom_permissions')[RolePermissions::IMPERSONATE]);
        $this->assertTrue(RolePermissions::managedLocallyOnly(RolePermissions::IMPERSONATE));

        foreach (RolePermissions::defaults() as $role => $permissions) {
            $this->assertNotContains(RolePermissions::IMPERSONATE, $permissions, $role);
        }
    }

    public function test_seeder_gives_the_permission_to_the_superadmin_role_only(): void
    {
        foreach (Role::all() as $role) {
            $this->assertSame(
                $role->name === 'Superadmin',
                $role->hasPermissionTo(RolePermissions::IMPERSONATE),
                $role->name,
            );
        }
    }

    public function test_migration_creates_the_permission_and_grants_it_to_the_superadmin_role_only(): void
    {
        Permission::query()->where('name', RolePermissions::IMPERSONATE)->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $migration = require database_path('migrations/2026_12_06_130000_add_impersonate_permission.php');
        $migration->up();
        $migration->up();

        $this->assertSame(1, Permission::query()->where('name', RolePermissions::IMPERSONATE)->where('guard_name', 'web')->count());

        foreach (Role::all() as $role) {
            $this->assertSame(
                $role->name === 'Superadmin',
                $role->permissions()->where('name', RolePermissions::IMPERSONATE)->exists(),
                $role->name,
            );
        }
    }

    public function test_package_manager_is_the_audited_one(): void
    {
        $this->assertInstanceOf(AuditedImpersonateManager::class, Impersonation::getFacadeRoot());
    }

    public function test_shared_texts_in_indonesian_and_english(): void
    {
        $this->assertSame('Masuk sebagai', __('filament-impersonate::action.label'));
        $this->assertSame('Kembali ke akun saya', __('filament-impersonate::banner.leave'));

        app()->setLocale('en');

        $this->assertSame('Sign in as', __('filament-impersonate::action.label'));
        $this->assertSame('Back to my account', __('filament-impersonate::banner.leave'));
    }

    // ── Who may impersonate ─────────────────────────────────────────────────

    public function test_only_the_superadmin_may_impersonate_by_default(): void
    {
        $this->assertTrue($this->userWithRole('Superadmin')->canImpersonate());

        foreach (['Admin', 'Koordinator', 'BOD', 'Approver', 'Employee'] as $role) {
            $this->assertFalse($this->clientUser($role)->canImpersonate(), $role);
            $this->assertTrue($this->clientUser($role, permissions: [RolePermissions::IMPERSONATE])->canImpersonate(), $role.' with the permission');
        }
    }

    public function test_account_without_the_permission_has_no_action_and_a_forged_call_changes_nothing(): void
    {
        $admin = $this->clientUser('Admin', DataScope::All);
        $employee = $this->employee($this->companyA)->user;

        $this->actingAs($admin);

        $table = Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$employee])
            ->assertActionHidden(TestAction::make('impersonate')->table($employee));
        $this->forgeTableAction($table, $employee)->assertNoRedirect();

        $this->forgeHeaderAction(
            Livewire::test(EditUser::class, ['record' => $employee->getRouteKey()])
                ->assertActionHidden('impersonate')
                ->assertDontSee('Masuk sebagai')
        )->assertNoRedirect();

        // The package action checks its rules again before entering.
        $this->assertFalse((new Impersonate('impersonate'))->impersonate($employee));
        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($admin->getKey(), Filament::auth()->id());
    }

    // ── Who can be impersonated ─────────────────────────────────────────────

    public function test_nobody_can_be_impersonated_without_a_signed_in_impersonator(): void
    {
        $this->assertFalse($this->userWithRole('Approver')->canBeImpersonated());
    }

    public function test_superadmin_is_never_a_target(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        $everything = $this->clientUser('Admin', DataScope::All, permissions: Permission::pluck('name')->all());

        $this->actingAs($this->userWithRole('Superadmin'));
        $this->assertFalse($superadmin->canBeImpersonated());

        $this->actingAs($everything);
        $this->assertTrue($everything->canImpersonate());
        $this->assertFalse($superadmin->canBeImpersonated());
    }

    public function test_account_that_may_not_open_the_panel_is_not_a_target(): void
    {
        $this->actingAs($this->userWithRole('Superadmin'));

        $this->assertTrue($this->clientUser('Employee')->canBeImpersonated());
        $this->assertFalse($this->clientUser('Employee', attributes: ['is_active' => false])->canBeImpersonated(), 'Inactive account.');
        $this->assertFalse(
            $this->userWithRole('Employee', ['tenant_id' => Tenant::factory()->inactive()->create()->id])->canBeImpersonated(),
            'Account of an inactive Klien.',
        );
        $this->assertFalse(User::factory()->create(['tenant_id' => $this->tenant->id])->canBeImpersonated(), 'Account without a role.');
    }

    public function test_impersonator_with_limited_reach_cannot_enter_an_account_with_wider_reach(): void
    {
        // Every permission, so only the reach rule can refuse.
        $limited = $this->clientUser('Admin', permissions: Permission::pluck('name')->all());
        $this->grantDataAccessTo($limited, $this->companyA->id);

        $wholeKlien = $this->employee($this->companyA, scope: DataScope::All)->user;
        $bothCompanies = $this->employee($this->companyA)->user;
        $bothCompanies->grantDataAccess(DataScope::Companies, companyIds: [$this->companyA->id, $this->companyB->id]);
        $sameCompany = $this->employee($this->companyA)->user;
        $sameCompany->grantDataAccess(DataScope::Companies, companyIds: [$this->companyA->id]);
        $own = $this->employee($this->companyA)->user;

        $this->actingAs($limited);

        $this->assertFalse($wholeKlien->canBeImpersonated(), 'Akses Data "Semua" is wider than one company.');
        $this->assertFalse($bothCompanies->canBeImpersonated(), 'Holds a company the impersonator does not.');
        $this->assertTrue($sameCompany->canBeImpersonated());
        $this->assertTrue($own->canBeImpersonated());

        // The other way round is allowed: "Semua" covers every company of the Klien.
        $this->actingAs($this->clientUser('Admin', DataScope::All, permissions: Permission::pluck('name')->all()));
        Once::flush();

        $this->assertTrue($wholeKlien->canBeImpersonated());
        $this->assertTrue($bothCompanies->canBeImpersonated());
    }

    public function test_impersonator_enters_only_accounts_inside_their_data_access(): void
    {
        $limited = $this->clientUser('Admin', permissions: [RolePermissions::IMPERSONATE]);
        $this->grantDataAccessTo($limited, $this->companyA->id);

        $inside = $this->employee($this->companyA)->user;
        $outside = $this->employee($this->companyB)->user;
        $unlinked = $this->clientUser('Employee');

        $this->actingAs($limited);

        $this->assertTrue($inside->canBeImpersonated());
        $this->assertFalse($outside->canBeImpersonated(), 'Worker of a company outside the Akses Data.');
        $this->assertFalse($unlinked->canBeImpersonated(), 'An account without a worker profile needs Akses Data "Semua".');

        $this->actingAs($this->clientUser('Admin', DataScope::All, permissions: [RolePermissions::IMPERSONATE]));
        Once::flush();

        $this->assertTrue($outside->canBeImpersonated());
        $this->assertTrue($unlinked->canBeImpersonated());
    }

    public function test_impersonator_never_enters_an_account_of_another_klien(): void
    {
        $otherTenant = Tenant::factory()->create();
        $otherCompany = Company::create(['tenant_id' => $otherTenant->id, 'name' => 'PT X', 'code' => 'X', 'is_active' => true]);
        $foreign = $this->employee($otherCompany)->user;
        $foreignUnlinked = $this->userWithRole('Employee', ['tenant_id' => $otherTenant->id]);
        $withoutKlien = $this->userWithRole('Employee');

        $this->actingAs($this->clientUser('Admin', DataScope::All, permissions: Permission::pluck('name')->all()));

        $this->assertFalse($foreign->canBeImpersonated());
        $this->assertFalse($foreignUnlinked->canBeImpersonated());
        $this->assertFalse($withoutKlien->canBeImpersonated());

        // The platform owner stands outside every Klien and reaches them all.
        $this->actingAs($this->userWithRole('Superadmin'));
        Once::flush();

        $this->assertTrue($foreign->canBeImpersonated());
        $this->assertTrue($foreignUnlinked->canBeImpersonated());
        $this->assertTrue($withoutKlien->canBeImpersonated());
    }

    public function test_target_with_a_permission_the_impersonator_lacks_is_refused(): void
    {
        $admin = $this->clientUser('Admin', DataScope::All, permissions: [RolePermissions::IMPERSONATE]);
        $fewer = $this->employee($this->companyA)->user;
        $direct = $this->employee($this->companyA, permissions: ['ViewAny:Role'])->user;
        // The Koordinator role holds "ApproveAllStages:Approval", which the Admin role does not.
        $viaRole = $this->employee($this->companyA, role: 'Koordinator')->user;

        $this->actingAs($admin);

        $this->assertTrue($fewer->canBeImpersonated(), 'Fewer permissions.');
        $this->assertTrue($this->clientUser('Admin', DataScope::All)->canBeImpersonated(), 'The same role.');
        $this->assertFalse($direct->canBeImpersonated(), 'A direct permission the impersonator lacks.');
        $this->assertFalse($viaRole->canBeImpersonated(), 'A role permission the impersonator lacks.');

        // The Superadmin passes every check through Gate::before, so the rule does not apply.
        $this->actingAs($this->userWithRole('Superadmin'));
        Once::flush();

        $this->assertTrue($direct->canBeImpersonated());
        $this->assertTrue($viaRole->canBeImpersonated());
    }

    // ── Entering ────────────────────────────────────────────────────────────

    public function test_superadmin_enters_another_account_from_the_users_table(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        $approver = $this->clientUser('Approver');

        Log::spy();
        $this->actingAs($superadmin);

        Livewire::test(ListUsers::class)
            ->assertActionVisible(TestAction::make('impersonate')->table($approver))
            ->assertActionHasLabel(TestAction::make('impersonate')->table($approver), 'Masuk sebagai')
            ->callAction(TestAction::make('impersonate')->table($approver))
            ->assertRedirect(Filament::getUrl());

        $this->assertTrue(Impersonation::isImpersonating());
        $this->assertSame($superadmin->getKey(), session('impersonated_by'));
        $this->assertSame($approver->getKey(), Filament::auth()->id());
        $this->assertSame(UserResource::getUrl('index'), session('impersonate.back_to'));
        $this->assertFalse(session()->has(EndLegacyImpersonationSession::LEGACY_SESSION_KEY));

        Log::shouldHaveReceived('info')->with('Impersonation started.', $this->logContext($superadmin, $approver))->once();
    }

    public function test_edit_page_offers_the_action_with_the_shared_confirmation(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        $approver = $this->clientUser('Approver');

        $this->actingAs($superadmin);

        Livewire::test(EditUser::class, ['record' => $approver->getRouteKey()])
            ->assertActionVisible('impersonate')
            ->assertActionHasLabel('impersonate', 'Masuk sebagai')
            ->mountAction('impersonate')
            ->assertMountedActionModalSee([
                'Masuk sebagai '.$approver->name.'?',
                'Semua tindakan selama sesi ini tercatat atas nama akun tersebut.',
            ])
            ->unmountAction()
            ->callAction('impersonate')
            ->assertRedirect(Filament::getUrl());

        $this->assertSame($superadmin->getKey(), Impersonation::getImpersonatorId());
        $this->assertSame($approver->getKey(), Filament::auth()->id());
        $this->assertSame(UserResource::getUrl('index'), session('impersonate.back_to'));
    }

    public function test_superadmin_cannot_enter_their_own_account_another_superadmin_or_an_inactive_account(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        $otherSuperadmin = $this->userWithRole('Superadmin');
        $inactive = $this->clientUser('Employee', attributes: ['is_active' => false]);

        $this->actingAs($superadmin);

        $table = Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$otherSuperadmin, $inactive, $superadmin])
            ->assertActionHidden(TestAction::make('impersonate')->table($otherSuperadmin))
            ->assertActionHidden(TestAction::make('impersonate')->table($inactive))
            ->assertActionHidden(TestAction::make('impersonate')->table($superadmin));

        foreach ([$otherSuperadmin, $inactive, $superadmin] as $target) {
            $this->forgeTableAction($table, $target)->assertNoRedirect();
            $this->forgeHeaderAction(
                Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
                    ->assertActionHidden('impersonate')
            )->assertNoRedirect();
            $this->assertFalse((new Impersonate('impersonate'))->impersonate($target));
        }

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($superadmin->getKey(), Filament::auth()->id());
    }

    public function test_nobody_enters_a_second_account_while_impersonating(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        // The first target may impersonate too, so only the running session can refuse.
        $admin = $this->clientUser('Admin', DataScope::All, permissions: [RolePermissions::IMPERSONATE]);
        $employee = $this->employee($this->companyA)->user;

        $this->enter($superadmin, $admin);

        $table = Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$employee])
            ->assertActionHidden(TestAction::make('impersonate')->table($employee));
        $this->forgeTableAction($table, $employee)->assertNoRedirect();

        $this->assertFalse((new Impersonate('impersonate'))->impersonate($employee));
        $this->assertSame($superadmin->getKey(), Impersonation::getImpersonatorId());
        $this->assertSame($admin->getKey(), Filament::auth()->id());
    }

    public function test_admin_with_the_permission_enters_only_accounts_within_their_rights(): void
    {
        $admin = $this->clientUser('Admin', DataScope::All, permissions: [RolePermissions::IMPERSONATE]);
        $employee = $this->employee($this->companyA)->user;
        $coordinator = $this->employee($this->companyA, role: 'Koordinator')->user;
        $inactive = $this->employee($this->companyB, attributes: ['is_active' => false])->user;

        $this->actingAs($admin);

        $table = Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$employee, $coordinator, $inactive])
            ->assertActionVisible(TestAction::make('impersonate')->table($employee))
            ->assertActionHidden(TestAction::make('impersonate')->table($coordinator))
            ->assertActionHidden(TestAction::make('impersonate')->table($inactive));

        foreach ([$coordinator, $inactive] as $target) {
            $this->forgeTableAction($table, $target)->assertNoRedirect();
            $this->forgeHeaderAction(
                Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
                    ->assertActionHidden('impersonate')
            )->assertNoRedirect();
            $this->assertFalse((new Impersonate('impersonate'))->impersonate($target));
        }

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($admin->getKey(), Filament::auth()->id());

        Livewire::test(EditUser::class, ['record' => $employee->getRouteKey()])
            ->assertActionVisible('impersonate')
            ->callAction('impersonate')
            ->assertRedirect(Filament::getUrl());

        $this->assertSame($admin->getKey(), Impersonation::getImpersonatorId());
        $this->assertSame($employee->getKey(), Filament::auth()->id());
    }

    public function test_users_table_checks_targets_without_a_query_per_row(): void
    {
        // Not the Superadmin, so the reach and permission comparisons are counted too.
        $admin = $this->clientUser('Admin', DataScope::All, permissions: [RolePermissions::IMPERSONATE]);
        $this->employee($this->companyA);
        $this->employee($this->companyB);

        $render = function () use ($admin): int {
            $this->actingAs($admin->fresh());
            DB::flushQueryLog();
            DB::enableQueryLog();

            Livewire::test(ListUsers::class)->assertOk();

            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        // Warms the permission cache.
        $render();
        $few = $render();

        foreach (['Employee', 'Koordinator', 'Approver', 'Employee', 'Intern'] as $role) {
            $this->employee($this->companyA, role: $role, permissions: ['ViewAny:Role']);
        }

        $this->assertSame($few, $render());
    }

    // ── Leaving ─────────────────────────────────────────────────────────────

    public function test_leave_route_returns_to_the_users_index_and_is_logged(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        $approver = $this->clientUser('Approver');

        Log::spy();
        $this->enter($superadmin, $approver);

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(UserResource::getUrl('index'));

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($superadmin->getKey(), Filament::auth()->id());

        Log::shouldHaveReceived('info')->with('Impersonation started.', $this->logContext($superadmin, $approver))->once();
        Log::shouldHaveReceived('info')->with('Impersonation ended.', $this->logContext($superadmin, $approver))->once();
        Log::shouldNotHaveReceived('warning');
    }

    public function test_leaving_is_logged_when_the_impersonated_account_is_gone(): void
    {
        $superadmin = $this->userWithRole('Superadmin');

        Log::spy();

        // The package fires this event without a target when that account no longer exists.
        event(new LeaveImpersonation($superadmin));

        Log::shouldHaveReceived('info')->with('Impersonation ended.', $this->logContext($superadmin, null))->once();
    }

    public function test_leave_route_without_an_impersonation_changes_nothing(): void
    {
        $approver = $this->clientUser('Approver');

        $this->actingAs($approver)
            ->get(route('filament-impersonate.leave'))
            ->assertRedirect('/');

        $this->assertAuthenticatedAs($approver);
    }

    public function test_leave_route_signs_out_when_the_impersonator_was_deleted(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        $approver = $this->clientUser('Approver');

        $this->enter($superadmin, $approver);
        $superadmin->delete();
        Log::spy();

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getLoginUrl());

        $this->assertSessionEnded();
        Log::shouldHaveReceived('warning')
            ->with('Impersonation ended: the impersonator may not return.', $this->logContext($superadmin, $approver))
            ->once();
    }

    public function test_leave_route_signs_out_when_the_impersonator_lost_the_permission(): void
    {
        $admin = $this->clientUser('Admin', DataScope::All, permissions: [RolePermissions::IMPERSONATE]);
        $employee = $this->employee($this->companyA)->user;

        $this->enter($admin, $employee);
        $admin->revokePermissionTo(RolePermissions::IMPERSONATE);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Log::spy();

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getLoginUrl());

        $this->assertSessionEnded();
        Log::shouldHaveReceived('warning')
            ->with('Impersonation ended: the impersonator may not return.', $this->logContext($admin, $employee))
            ->once();
    }

    public function test_leave_route_signs_out_when_the_impersonator_is_no_longer_superadmin(): void
    {
        $former = $this->userWithRole('Superadmin');
        $approver = $this->clientUser('Approver');

        $this->enter($former, $approver);
        $former->syncRoles(['Admin']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getLoginUrl());

        $this->assertSessionEnded();
    }

    public function test_leave_route_signs_out_when_the_impersonator_was_deactivated(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        $approver = $this->clientUser('Approver');

        $this->enter($superadmin, $approver);
        $superadmin->update(['is_active' => false]);
        Log::spy();

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getLoginUrl());

        $this->assertSessionEnded();
        Log::shouldHaveReceived('warning')
            ->with('Impersonation ended: the impersonator may not return.', $this->logContext($superadmin, $approver))
            ->once();
    }

    public function test_guest_never_gets_the_impersonator_account_back(): void
    {
        $superadmin = $this->userWithRole('Superadmin');

        Log::spy();

        $this->withSession([
            'impersonated_by' => $superadmin->getKey(),
            'impersonator_guard' => 'web',
            'impersonator_guard_using' => 'web',
        ])
            ->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getLoginUrl())
            ->assertSessionMissing('impersonated_by')
            ->assertSessionMissing('impersonator_guard')
            ->assertSessionMissing('impersonator_guard_using');

        $this->assertGuest('web');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_logging_out_while_impersonating_is_logged(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        $approver = $this->clientUser('Approver');

        $this->enter($superadmin, $approver);
        Log::spy();

        Filament::auth()->logout();

        $this->assertFalse(Impersonation::isImpersonating());
        Log::shouldHaveReceived('info')->with('Impersonation ended.', Mockery::on(
            fn (array $context): bool => array_keys($context) === ['impersonator_id', 'impersonated_id', 'ip']
                && $context['impersonator_id'] === $superadmin->getKey()
                && $context['ip'] === '127.0.0.1'
        ))->once();
    }

    // ── Banner and web push ─────────────────────────────────────────────────

    public function test_panel_shows_the_banner_and_skips_web_push_while_impersonating(): void
    {
        config(['services.onesignal.web_app_id' => 'test-app-id']);

        $superadmin = $this->userWithRole('Superadmin', ['name' => 'Admin Pusat']);
        $approver = $this->clientUser('Approver', attributes: ['name' => 'Rina Approver']);

        $this->enter($superadmin, $approver);

        $this->get(Filament::getUrl())
            ->assertOk()
            ->assertSee('id="impersonate-banner"', false)
            ->assertSeeInOrder([
                'Anda sedang masuk sebagai',
                'Rina Approver',
                'Akun Anda:',
                'Admin Pusat',
                route('filament-impersonate.leave'),
                'Kembali ke akun saya',
            ])
            ->assertDontSee('OneSignalSDK');

        app()->setLocale('en');

        $this->get(Filament::getUrl())
            ->assertOk()
            ->assertSeeInOrder([
                'You are signed in as',
                'Rina Approver',
                'Your account:',
                'Admin Pusat',
                'Back to my account',
            ]);
    }

    public function test_panel_has_no_banner_and_keeps_web_push_without_impersonation(): void
    {
        config(['services.onesignal.web_app_id' => 'test-app-id']);

        $this->actingAs($this->clientUser('Approver'))
            ->get(Filament::getUrl())
            ->assertOk()
            ->assertDontSee('impersonate-banner')
            ->assertDontSee('Kembali ke akun saya')
            ->assertSee('OneSignalSDK');
    }

    // ── Attendance while impersonating ──────────────────────────────────────

    public function test_check_in_and_check_out_are_refused_while_impersonating(): void
    {
        $this->travelTo(today()->setTime(8, 0));
        $employee = $this->employee($this->companyA);

        $this->enter($this->userWithRole('Superadmin'), $employee->user);

        foreach ([PresensiWidget::class, AbsenHariIni::class] as $component) {
            foreach (['processCheckIn', 'processCheckOut'] as $method) {
                Livewire::test($component)
                    ->call($method)
                    ->assertReturned(fn (array $result): bool => $result['ok'] === false
                        && $result['status'] === 403
                        && $result['message'] === self::BLOCKED)
                    ->assertNotified(self::BLOCKED);
            }

            Livewire::test($component)
                ->call('issueLivenessChallenge', 'check_in')
                ->assertReturned(['ok' => false, 'message' => self::BLOCKED])
                ->assertNotified(self::BLOCKED);
        }

        $this->assertSame(0, Attendance::count());
    }

    public function test_the_same_check_in_is_recorded_by_the_worker_in_person(): void
    {
        $this->travelTo(today()->setTime(8, 0));
        $employee = $this->employee($this->companyA);

        $this->actingAs($employee->user);

        Livewire::test(PresensiWidget::class)
            ->call('processCheckIn')
            ->assertReturned(fn (array $result): bool => $result['ok'] === true);

        $this->assertSame(1, Attendance::count());
    }

    public function test_selfie_and_master_face_are_refused_while_impersonating(): void
    {
        config(['filesystems.default' => 'public']);
        Storage::fake('public');

        $this->companyA->policy()->update(['require_face_recognition' => true, 'require_photo' => true]);
        $employee = $this->employee($this->companyA);
        Storage::disk('public')->put('attendance-photos/mine.jpg', 'face');
        $token = SelfieUploadToken::issue('attendance-photos/mine.jpg', $employee->user);

        $this->enter($this->userWithRole('Superadmin'), $employee->user);

        $this->postJson(route('upload.selfie'), ['photo' => UploadedFile::fake()->image('selfie.jpg', 200, 200)])
            ->assertForbidden()
            ->assertExactJson(['success' => false, 'message' => self::BLOCKED]);

        $this->assertSame(['attendance-photos/mine.jpg'], Storage::disk('public')->allFiles());

        Livewire::test(AbsenHariIni::class)
            ->callAction('updateMasterFace', data: ['master_face_photo' => $token])
            ->assertNotified(self::BLOCKED);

        $this->assertNull($employee->fresh()->master_face_photo);
    }

    // ── Sessions of the former "Login sebagai" ──────────────────────────────

    public function test_session_of_the_former_implementation_is_ended_once(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        $approver = $this->clientUser('Approver');

        $this->actingAs($approver)
            ->withSession([EndLegacyImpersonationSession::LEGACY_SESSION_KEY => $superadmin->getKey()])
            ->get(Filament::getUrl())
            ->assertRedirect(Filament::getLoginUrl())
            ->assertSessionMissing(EndLegacyImpersonationSession::LEGACY_SESSION_KEY);

        $this->assertGuest('web');
        $this->assertFalse(session()->has(Filament::auth()->getName()));

        // Signing in again works as usual: the key is gone.
        $this->actingAs($approver)
            ->get(Filament::getUrl())
            ->assertOk();

        $this->assertAuthenticatedAs($approver);
    }

    public function test_session_of_the_former_implementation_is_ended_outside_the_panel_too(): void
    {
        $superadmin = $this->userWithRole('Superadmin');
        $approver = $this->clientUser('Approver');

        $this->actingAs($approver)
            ->withSession([EndLegacyImpersonationSession::LEGACY_SESSION_KEY => $superadmin->getKey()])
            ->post(route('upload.selfie'))
            ->assertRedirect(Filament::getLoginUrl())
            ->assertSessionMissing(EndLegacyImpersonationSession::LEGACY_SESSION_KEY);

        $this->assertGuest('web');
    }

    public function test_former_leave_route_is_gone(): void
    {
        $this->actingAs($this->clientUser('Approver'))
            ->post('/impersonate/leave')
            ->assertNotFound();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function userWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user->fresh();
    }

    /**
     * An account of the test's Klien.
     *
     * @param  list<string>  $permissions  direct permissions on top of the role's
     * @param  array<string, mixed>  $attributes
     */
    private function clientUser(string $role, ?DataScope $scope = null, array $permissions = [], array $attributes = []): User
    {
        $user = User::factory()->create(['tenant_id' => $this->tenant->id, ...$attributes]);
        $user->assignRole($role);

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        if ($scope !== null) {
            $user->grantDataAccess($scope);
        }

        return $user->fresh();
    }

    /**
     * A worker of $company with a login account of that company's Klien.
     *
     * @param  list<string>  $permissions
     * @param  array<string, mixed>  $attributes
     */
    private function employee(Company $company, string $role = 'Employee', ?DataScope $scope = null, array $permissions = [], array $attributes = []): Employee
    {
        $user = User::factory()->create(['tenant_id' => $company->tenant_id, ...$attributes]);
        $user->assignRole($role);

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        if ($scope !== null) {
            $user->grantDataAccess($scope);
        }

        $employee = Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'division_id' => Division::firstOrCreate(['company_id' => $company->id, 'name' => 'Operasional'], ['is_active' => true])->id,
            'job_level_id' => JobLevel::firstOrCreate(['name' => 'Staff'], ['level_order' => 1])->id,
            'job_title_id' => JobTitle::firstOrCreate(['name' => 'Staff Operasional'])->id,
            'nip' => 'IMP-'.$user->id,
            'full_name' => "Karyawan {$user->id}",
            'status' => 'active',
        ]);

        return $employee->fresh();
    }

    private function enter(User $impersonator, User $target): void
    {
        $this->actingAs($impersonator);

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('impersonate')->table($target));

        $this->assertSame($target->getKey(), Filament::auth()->id());
    }

    private function forgeTableAction(Testable $page, User $target): Testable
    {
        return $page
            ->call('mountAction', 'impersonate', [], ['table' => true, 'recordKey' => (string) $target->getKey()])
            ->call('callMountedAction');
    }

    private function forgeHeaderAction(Testable $page): Testable
    {
        return $page
            ->call('mountAction', 'impersonate')
            ->call('callMountedAction');
    }

    private function logContext(User $impersonator, ?User $impersonated): ClosureMatcher
    {
        return Mockery::on(
            fn (array $context): bool => array_keys($context) === ['impersonator_id', 'impersonated_id', 'ip']
                && $context['impersonator_id'] === $impersonator->getKey()
                && $context['impersonated_id'] === $impersonated?->getKey()
                && $context['ip'] === '127.0.0.1'
        );
    }

    private function assertSessionEnded(): void
    {
        $this->assertGuest('web');
        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertFalse(session()->has(Filament::auth()->getName()));
    }
}
