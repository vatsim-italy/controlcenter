<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ScheduledCommandsTest extends TestCase
{
    #[Test]
    public function every_scheduled_artisan_command_exists(): void
    {
        $kernel = $this->app->make(Kernel::class);
        $commands = array_keys($kernel->all());
        $checked = 0;

        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if (preg_match("/artisan['\"]? ([\w:-]+)/", (string) $event->command, $matches)) {
                $this->assertContains($matches[1], $commands);
                $checked++;
            }
        }

        $this->assertGreaterThan(0, $checked);
    }
}
