<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Automation\ErrorScreenshotStore;
use Tests\TestCase;

final class ErrorScreenshotStoreTest extends TestCase
{
    public function test_clear_removes_only_png_screenshots_from_the_worker_folder(): void
    {
        $directory = ErrorScreenshotStore::directory();
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        $png = $directory.DIRECTORY_SEPARATOR.'clear-test-'.uniqid().'.png';
        $keep = $directory.DIRECTORY_SEPARATOR.'keep-test-'.uniqid().'.txt';
        file_put_contents($png, 'png');
        file_put_contents($keep, 'keep');

        try {
            $removed = ErrorScreenshotStore::clear();

            $this->assertGreaterThanOrEqual(1, $removed);
            $this->assertFileDoesNotExist($png);
            $this->assertFileExists($keep);
        } finally {
            @unlink($png);
            @unlink($keep);
        }
    }

    public function test_clear_is_safe_when_the_folder_is_missing(): void
    {
        $this->assertIsInt(ErrorScreenshotStore::clear());
    }
}
