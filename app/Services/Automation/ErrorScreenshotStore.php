<?php

declare(strict_types=1);

namespace App\Services\Automation;

/**
 * Screenshots the automation worker writes when a step fails. They are kept
 * only for the release check or release fetch that produced them.
 */
final class ErrorScreenshotStore
{
    public static function directory(): string
    {
        return base_path('automation-worker'.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'screenshots');
    }

    /** Delete every worker screenshot and return how many files were removed. */
    public static function clear(): int
    {
        $directory = self::directory();
        if (! is_dir($directory)) {
            return 0;
        }

        $removed = 0;
        foreach (glob($directory.DIRECTORY_SEPARATOR.'*.png') ?: [] as $file) {
            if (is_file($file) && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }
}
