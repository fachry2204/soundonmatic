<?php

namespace Tests\Feature;

use App\Services\Automation\LocalSystemManager;
use Tests\TestCase;

class StartupLoginTest extends TestCase
{
    public function test_login_renders_without_resolving_windows_process_discovery(): void
    {
        $this->app->bind(LocalSystemManager::class, function () {
            throw new \RuntimeException('Process discovery is unavailable during startup');
        });

        $this->get('/login')->assertOk()->assertSee('Masuk ke dashboard')
            ->assertViewHas('systemStatus', fn ($status) => $status['server'] === true)
            ->assertSee('window.setTimeout(poll, 5000)', false);
    }
}
