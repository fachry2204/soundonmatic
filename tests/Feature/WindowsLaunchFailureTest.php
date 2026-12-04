<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Automation\LocalSystemManager;
use RuntimeException;
use Tests\TestCase;

final class WindowsLaunchFailureTest extends TestCase
{
    public function test_a_failed_windows_launch_reports_the_reason_from_powershell(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Windows only.');
        }
        $method = new \ReflectionMethod(LocalSystemManager::class, 'startDetachedWindowsProcess');
        $method->setAccessible(true);

        try {
            $method->invoke(app(LocalSystemManager::class), 'C:\does-not-exist\missing-runtime.exe', [], storage_path('logs/test-out.log'), storage_path('logs/test-err.log'));
            $this->fail('A missing executable must not be reported as started.');
        } catch (RuntimeException $error) {
            $this->assertStringStartsWith('WINDOWS_LAUNCH_FAILED:missing-runtime.exe: ', $error->getMessage());
            $this->assertGreaterThan(40, strlen($error->getMessage()));
        }
    }
}
