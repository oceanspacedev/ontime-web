<?php

namespace Tests\Feature;

use Tests\TestCase;

class HorizonConfigTest extends TestCase
{
    public function test_the_master_process_has_room_to_boot(): void
    {
        $this->assertGreaterThanOrEqual(128, config('horizon.memory_limit'));
    }

    public function test_every_deployed_environment_starts_a_worker(): void
    {
        foreach (['production', 'staging', 'local'] as $environment) {
            $supervisors = config("horizon.environments.{$environment}");

            $this->assertIsArray($supervisors, $environment);
            $this->assertNotEmpty($supervisors, $environment);

            foreach (array_keys($supervisors) as $supervisor) {
                $this->assertArrayHasKey($supervisor, config('horizon.defaults'), "{$environment}: {$supervisor}");
                $this->assertGreaterThan(0, $supervisors[$supervisor]['maxProcesses'] ?? config("horizon.defaults.{$supervisor}.maxProcesses"), "{$environment}: {$supervisor}");
            }
        }
    }
}
