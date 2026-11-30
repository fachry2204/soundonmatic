<?php

namespace Tests\Feature;

use App\Exceptions\ProcessInspectionUnavailable;
use App\Models\User;
use App\Services\Automation\LocalSystemManager;
use App\Services\Automation\WindowsProcessInspector;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class WorkerInspectionFailureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (PHP_OS_FAMILY !== 'Windows') $this->markTestSkipped('Windows process discovery');
        $this->app->instance('env', 'production');
        Cache::flush();
        $this->app->instance(WindowsProcessInspector::class, new class extends WindowsProcessInspector {
            public function read(): string { throw new ProcessInspectionUnavailable('Inspection unavailable in test'); }
        });
    }

    public function test_authenticated_dashboard_remains_available_when_windows_inspection_fails(): void
    {
        \Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => AccessControlSeeder::class, '--force' => true]);
        $user = User::factory()->create();
        $user->assignRole('Admin');
        $this->actingAs($user)->get('/')->assertOk()
            ->assertSee('Pemeriksaan worker terganggu.')
            ->assertSee('Dashboard Rilisan');
        $status = app(LocalSystemManager::class)->displayStatus();
        $this->assertNull($status['release_workers']);
        $this->assertFalse(LocalSystemManager::workersStopped($status));
    }

    public function test_login_status_returns_unknown_instead_of_error_500(): void
    {
        $this->get('/login/system-status')->assertOk()
            ->assertJsonPath('release_workers', null)
            ->assertJsonPath('queues_online', null)
            ->assertJsonStructure(['status_error']);
    }

    public function test_lifecycle_status_still_fails_if_worker_ownership_cannot_be_checked(): void
    {
        // Display fallback must never make an update/stop check appear safe.
        app(LocalSystemManager::class)->displayStatus();
        $this->expectException(ProcessInspectionUnavailable::class);
        app(LocalSystemManager::class)->status();
    }

    public function test_monitor_recovers_after_process_inspection_is_available_again(): void
    {
        $this->assertArrayHasKey('status_error', app(LocalSystemManager::class)->displayStatus());
        $this->app->instance(WindowsProcessInspector::class, new class extends WindowsProcessInspector {
            public function read(): string { return "CommandLine=php probe.php\nProcessId=123\n"; }
        });
        $this->travel(4)->seconds();
        $status = app(LocalSystemManager::class)->displayStatus();
        $this->assertArrayNotHasKey('status_error', $status);
        $this->assertSame(0, $status['release_workers']);
    }

    public function test_unrelated_failures_are_not_disguised_as_process_inspection_problems(): void
    {
        $this->app->instance(WindowsProcessInspector::class, new class extends WindowsProcessInspector {
            public function read(): string { throw new \LogicException('Unexpected application defect'); }
        });
        $this->expectException(\LogicException::class);
        app(LocalSystemManager::class)->displayStatus();
    }
}
