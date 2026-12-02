<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Automation\ErrorScreenshotStore;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves the error screenshots written by the automation worker. Only plain
 * PNG file names from the worker's screenshot folder are accepted.
 */
final class AutomationScreenshotController extends Controller
{
    public function show(string $file): BinaryFileResponse|Response
    {
        Gate::authorize('automation.view');

        if (preg_match('/^[A-Za-z0-9._-]+\.png$/', $file) !== 1) {
            abort(404);
        }

        $directory = realpath(ErrorScreenshotStore::directory());
        $path = $directory === false ? false : realpath($directory.DIRECTORY_SEPARATOR.$file);
        if ($path === false || ! str_starts_with($path, $directory.DIRECTORY_SEPARATOR) || ! is_file($path)) {
            abort(404);
        }

        return response()->file($path, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
