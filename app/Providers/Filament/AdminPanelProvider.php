<?php

namespace App\Providers\Filament;

use App\Filament\Widgets\PresensiWidget;
use App\Filament\Widgets\UserProfileWidget;
use App\Http\Middleware\EndLegacyImpersonationSession;
use App\Support\WasteReport;
use Apriansyahrs\MekayaTheme\Auth\MekayaLogin;
use Apriansyahrs\MekayaTheme\MekayaPlugin;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use STS\FilamentImpersonate\Facades\Impersonation;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(MekayaLogin::class)
            // WhatsApp OTP and email OTP / magic link below the password form, as in gais-web.
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
                fn () => view('auth.login-extra'),
            )
            // OneSignal web push: links the signed-in user's browser for reminders and approvals. Skipped while
            // impersonating ("Masuk sebagai"), so the account's pushes never go to the impersonator's browser.
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => Impersonation::isImpersonating() ? '' : view('filament.hooks.onesignal'),
            )
            // Tautan Horizon dan Log Viewer di footer sidebar Mekaya (hanya untuk yang berhak, lihat ObservabilityAccess).
            ->renderHook(
                PanelsRenderHook::SIDEBAR_FOOTER,
                fn () => view('filament.observability-sidebar-footer'),
            )
            ->databaseNotifications()
            ->databaseTransactions()
            ->plugins([
                MekayaPlugin::make(),
                FilamentShieldPlugin::make()
                    ->gridColumns([
                        'default' => 1,
                        'sm' => 2,
                        'lg' => 3,
                    ])
                    ->sectionColumnSpan(1)
                    ->checkboxListColumns([
                        'default' => 1,
                        'sm' => 2,
                        'lg' => 2,
                    ])
                    ->resourceCheckboxListColumns([
                        'default' => 1,
                        'sm' => 2,
                    ]),
            ])
            // The Mekaya theme plus this panel's own views and the appshell rules shared with gais-web. After the
            // plugin, which points the panel at the package's bare theme.
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->registration(false)
            // Tailwind red (500 = #FB2C36) matches the mobile app's brand red, #F22929 in mobile/src/theme.ts.
            ->colors([
                'primary' => Color::Red,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->navigationItems([
                // Food waste report on CESA for coordinators and F&B crew (see WasteReport).
                NavigationItem::make('Waste')
                    ->url(config('services.cesa.waste_url'), shouldOpenInNewTab: true)
                    ->icon('heroicon-o-trash')
                    ->group('Jadwal & Shift')
                    ->sort(10)
                    ->visible(fn (): bool => WasteReport::urlFor(auth()->user()) !== null),
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                UserProfileWidget::class,
                PresensiWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                EndLegacyImpersonationSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
