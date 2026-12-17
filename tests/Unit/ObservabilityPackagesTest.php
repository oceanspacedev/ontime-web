<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Horizon and the Log Viewer are wired the same way as dnd-web, gais-web and helpdesk-web.
 */
class ObservabilityPackagesTest extends TestCase
{
    public function test_composer_requires_horizon_and_log_viewer(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true);

        $this->assertIsArray($composer);
        $this->assertArrayHasKey('laravel/horizon', $composer['require']);
        $this->assertArrayHasKey('opcodesio/log-viewer', $composer['require']);
    }

    public function test_providers_and_support_classes_are_wired(): void
    {
        $root = dirname(__DIR__, 2);
        $providers = (string) file_get_contents($root.'/bootstrap/providers.php');

        $this->assertFileExists($root.'/app/Providers/HorizonServiceProvider.php');
        $this->assertFileExists($root.'/app/Support/ObservabilityAccess.php');
        $this->assertFileExists($root.'/config/horizon.php');
        $this->assertFileExists($root.'/config/log-viewer.php');
        $this->assertStringContainsString('HorizonServiceProvider::class', $providers);
        // The links live in the sidebar footer, not in a navigation group.
        $panel = (string) file_get_contents($root.'/app/Providers/Filament/AdminPanelProvider.php');
        $this->assertStringContainsString('PanelsRenderHook::SIDEBAR_FOOTER', $panel);
        $this->assertStringContainsString("view('filament.observability-sidebar-footer')", $panel);
        $this->assertStringNotContainsString('ObservabilityAccess::filamentNavigationItems()', $panel);
        $this->assertStringContainsString('ObservabilityAccess::filamentNavigationItems()', (string) file_get_contents($root.'/resources/views/filament/observability-sidebar-footer.blade.php'));
        $this->assertStringContainsString('ObservabilityAccess::canViewHorizon(', (string) file_get_contents($root.'/app/Providers/HorizonServiceProvider.php'));
        $this->assertStringContainsString('horizon:snapshot', (string) file_get_contents($root.'/routes/console.php'));
        $this->assertStringContainsString("'queue' => ['notifications', 'default', 'exports']", (string) file_get_contents($root.'/config/horizon.php'));
        // `composer run dev` runs `php artisan dev`; HorizonConfigTest checks that Horizon is one of its processes.
        $this->assertStringContainsString('@php artisan dev', (string) file_get_contents($root.'/composer.json'));
    }
}
