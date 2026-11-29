<?php

namespace Tests\Feature;

use App\Services\Automation\LocalSystemManager;
use Tests\TestCase;

class UpdateWorkerGuardTest extends TestCase
{
    public function test_active_update_blocks_every_worker_start_and_releases_after_failure(): void
    {
        $original = storage_path();
        $directory = sys_get_temp_dir().'/Soundfresh update guard '.bin2hex(random_bytes(5));
        mkdir($directory.'/app/updates', 0777, true);
        $this->app->useStoragePath($directory);
        $lock = fopen($directory.'/app/updates/download.lock', 'c');
        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $this->assertTrue(LocalSystemManager::updateInProgress());
            foreach (['start', 'startQueueWorkers', 'startRejectionWorker'] as $method) {
                try {
                    (new LocalSystemManager)->$method();
                    $this->fail('Worker start must be blocked during update.');
                } catch (\RuntimeException $error) {
                    $this->assertStringContainsString('Pembaruan sedang berlangsung', $error->getMessage());
                }
            }
            $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('soundmatic:auto-run'));
            flock($lock, LOCK_UN);
            $this->assertFalse(LocalSystemManager::updateInProgress());
        } finally {
            fclose($lock);
            $this->app->useStoragePath($original);
        }
    }

    public function test_windows_process_snapshot_works_when_wmic_is_not_on_path(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') $this->markTestSkipped('Windows process inspection');
        $original = getenv('PATH');
        try {
            putenv('PATH='.getenv('SystemRoot').'\\System32');
            $method = new \ReflectionMethod(LocalSystemManager::class, 'windowsProcessListing');
            $snapshot = $method->invoke(new LocalSystemManager);
            $this->assertMatchesRegularExpression('/^ProcessId='.getmypid().'$/m', $snapshot);
            $this->assertStringContainsString('CommandLine=', $snapshot);
            $this->assertStringNotContainsString("\0", $snapshot);
        } finally {
            putenv('PATH='.$original);
        }
    }
}
