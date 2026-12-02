<?php

declare(strict_types=1);

namespace App\Services\Automation;

use RuntimeException;
use ZipArchive;

/**
 * Applies an application-code package (SoundMatic-App-vX.Y.Z.zip) to the installed
 * copy. Only the code folders listed in REPLACE change; .env, storage, the SQLite
 * database and worker runtime data are never touched. Each folder is swapped with
 * its staged copy and the previous version is kept in a backup so a failed swap
 * can be rolled back.
 */
final class AppPayloadInstaller
{
    /** Paths inside the package that replace the installed copy. */
    public const REPLACE = [
        'app',
        'bootstrap',
        'config',
        'resources',
        'routes',
        'vendor',
        'public/build',
        'database/migrations',
        'database/seeders',
        'database/factories',
        'artisan',
        'composer.json',
        'composer.lock',
        'automation-worker/dist',
        'automation-worker/node_modules',
        'automation-worker/config',
        'automation-worker/package.json',
    ];

    public function __construct(private readonly string $root) {}

    /** Extract a package into $stageDirectory after checking every entry name. */
    public function stage(string $zipPath, string $stageDirectory): string
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Paket update tidak dapat dibuka.');
        }

        try {
            $manifest = $zip->getFromName('manifest.json');
            $data = is_string($manifest) ? json_decode($manifest, true) : null;
            $version = is_array($data) ? (string) ($data['version'] ?? '') : '';
            if (! preg_match('/^\d+\.\d+\.\d+$/', $version)) {
                throw new RuntimeException('Paket update tidak memiliki versi yang valid.');
            }

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);
                if (str_contains($name, '..') || str_starts_with($name, '/') || str_starts_with($name, '\\') || preg_match('/^[A-Za-z]:/', $name)) {
                    throw new RuntimeException('Paket update berisi path yang tidak aman: '.$name);
                }
            }

            if (! is_dir($stageDirectory) && ! mkdir($stageDirectory, 0755, true)) {
                throw new RuntimeException('Folder staging update tidak dapat dibuat.');
            }
            if (! $zip->extractTo($stageDirectory)) {
                throw new RuntimeException('Paket update gagal diekstrak.');
            }
        } finally {
            $zip->close();
        }

        return $version;
    }

    /** Swap every REPLACE path with its staged copy, rolling back on failure. */
    public function apply(string $stageDirectory, string $backupDirectory): void
    {
        $swapped = [];
        try {
            foreach (self::REPLACE as $relative) {
                $source = $stageDirectory.DIRECTORY_SEPARATOR.$this->native($relative);
                if (! file_exists($source)) {
                    continue;
                }
                $target = $this->root.DIRECTORY_SEPARATOR.$this->native($relative);
                $backup = $backupDirectory.DIRECTORY_SEPARATOR.$this->native($relative);
                $this->ensureParent($backup);
                $this->ensureParent($target);

                $hadTarget = file_exists($target);
                if ($hadTarget && ! rename($target, $backup)) {
                    throw new RuntimeException('Tidak dapat memindahkan '.$relative.' ke backup.');
                }
                if (! rename($source, $target)) {
                    if ($hadTarget) {
                        rename($backup, $target);
                    }
                    throw new RuntimeException('Tidak dapat memasang '.$relative.'.');
                }
                $swapped[] = ['relative' => $relative, 'had_target' => $hadTarget];
            }
        } catch (RuntimeException $error) {
            foreach (array_reverse($swapped) as $item) {
                $target = $this->root.DIRECTORY_SEPARATOR.$this->native($item['relative']);
                $backup = $backupDirectory.DIRECTORY_SEPARATOR.$this->native($item['relative']);
                if (file_exists($target)) {
                    $this->remove($target);
                }
                if ($item['had_target'] && file_exists($backup)) {
                    rename($backup, $target);
                }
            }

            throw $error;
        }
    }

    /** Put back every folder that has a backup, used when a migration fails after the swap. */
    public function restore(string $backupDirectory): void
    {
        foreach (self::REPLACE as $relative) {
            $backup = $backupDirectory.DIRECTORY_SEPARATOR.$this->native($relative);
            if (! file_exists($backup)) {
                continue;
            }
            $target = $this->root.DIRECTORY_SEPARATOR.$this->native($relative);
            if (file_exists($target)) {
                $this->remove($target);
            }
            $this->ensureParent($target);
            rename($backup, $target);
        }
    }

    /** Compiled Laravel config can name providers that the new vendor no longer ships. */
    public function clearBootstrapCache(): void
    {
        foreach (glob($this->root.DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'cache'.DIRECTORY_SEPARATOR.'*.php') ?: [] as $file) {
            @unlink($file);
        }
    }

    /** Set SOUNDMATIC_APP_VERSION in the installed .env, keeping every other line. */
    public function setVersion(string $version): void
    {
        $path = $this->root.DIRECTORY_SEPARATOR.'.env';
        $content = is_file($path) ? (string) file_get_contents($path) : '';
        $line = 'SOUNDMATIC_APP_VERSION='.$version;
        $updated = preg_match('/^SOUNDMATIC_APP_VERSION=.*$/m', $content) === 1
            ? preg_replace('/^SOUNDMATIC_APP_VERSION=.*$/m', $line, $content, 1)
            : rtrim($content, "\r\n")."\n".$line."\n";
        file_put_contents($path.'.tmp', $updated);
        if (! rename($path.'.tmp', $path)) {
            throw new RuntimeException('Tidak dapat menulis versi baru ke .env.');
        }
    }

    private function native(string $relative): string
    {
        return str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private function ensureParent(string $path): void
    {
        $parent = dirname($path);
        if (! is_dir($parent) && ! mkdir($parent, 0755, true)) {
            throw new RuntimeException('Folder tujuan tidak dapat dibuat: '.$parent);
        }
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path.DIRECTORY_SEPARATOR.$entry);
                }
            }
            rmdir($path);

            return;
        }
        @unlink($path);
    }
}
