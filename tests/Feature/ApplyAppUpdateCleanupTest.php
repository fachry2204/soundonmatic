<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\ApplyAppUpdate;
use Tests\TestCase;

final class ApplyAppUpdateCleanupTest extends TestCase
{
    public function test_cleanup_removes_nested_backup_and_never_throws(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'soundmatic-cleanup-'.bin2hex(random_bytes(3));
        mkdir($dir.DIRECTORY_SEPARATOR.'a'.DIRECTORY_SEPARATOR.'b', 0777, true);
        file_put_contents($dir.DIRECTORY_SEPARATOR.'a'.DIRECTORY_SEPARATOR.'b'.DIRECTORY_SEPARATOR.'file.txt', 'x');

        $method = new \ReflectionMethod(ApplyAppUpdate::class, 'removeDirectory');
        $method->invoke(new ApplyAppUpdate, $dir);

        $this->assertDirectoryDoesNotExist($dir);
        // A missing path is also a no-op.
        $method->invoke(new ApplyAppUpdate, $dir);
    }
}
