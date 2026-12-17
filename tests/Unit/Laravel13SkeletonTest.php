<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class Laravel13SkeletonTest extends TestCase
{
    public function test_project_uses_laravel_13_entrypoints_and_env_names(): void
    {
        $root = dirname(__DIR__, 2);

        $artisan = (string) file_get_contents($root.'/artisan');
        $index = (string) file_get_contents($root.'/public/index.php');
        $phpunit = (string) file_get_contents($root.'/phpunit.xml');
        $composer = json_decode((string) file_get_contents($root.'/composer.json'), true);

        $this->assertTrue(str_starts_with((string) ($composer['require']['laravel/framework'] ?? ''), '^13.'));
        $this->assertTrue(str_starts_with((string) ($composer['require']['filament/filament'] ?? ''), '^5.'));
        $this->assertTrue(str_starts_with((string) ($composer['require']['livewire/livewire'] ?? ''), '^4.'));
        $this->assertFileDoesNotExist($root.'/app/Providers/AuthServiceProvider.php');
        $this->assertStringContainsString('handleCommand', $artisan);
        $this->assertStringNotContainsString('Contracts\\Console\\Kernel', $artisan);
        $this->assertStringContainsString('handleRequest', $index);
        $this->assertStringNotContainsString('Contracts\\Http\\Kernel', $index);
        $this->assertFileDoesNotExist($root.'/app/Http/Kernel.php');
        $this->assertFileDoesNotExist($root.'/app/Console/Kernel.php');
        $this->assertFileDoesNotExist($root.'/app/Exceptions/Handler.php');
        $this->assertFileDoesNotExist($root.'/app/Providers/RouteServiceProvider.php');
        $this->assertFileDoesNotExist($root.'/app/Providers/EventServiceProvider.php');
        $this->assertFileDoesNotExist($root.'/tests/CreatesApplication.php');
        $this->assertStringContainsString('CACHE_STORE', $phpunit);
        $this->assertStringNotContainsString('CACHE_DRIVER', $phpunit);
        $this->assertStringNotContainsString('MAIL_ENCRYPTION', $phpunit);
        $this->assertStringNotContainsString('BROADCAST_DRIVER', $phpunit);
    }

    public function test_livewire_config_uses_v4_schema_and_filament_avoids_badge_column(): void
    {
        $root = dirname(__DIR__, 2);
        $livewire = (string) file_get_contents($root.'/config/livewire.php');

        $this->assertStringContainsString("'component_layout' => 'layouts::app'", $livewire);
        $this->assertStringContainsString("'disk' => 'public'", $livewire);
        $this->assertStringContainsString("'directory' => 'livewire-tmp'", $livewire);
        $this->assertStringNotContainsString("'layout' =>", $livewire);
        $this->assertStringNotContainsString("'lazy_placeholder' =>", $livewire);
        $this->assertStringNotContainsString("'back_button_cache' =>", $livewire);

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app/Filament'));

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $this->assertStringNotContainsString('BadgeColumn', (string) file_get_contents($file->getPathname()), $file->getPathname());
        }
    }
}
