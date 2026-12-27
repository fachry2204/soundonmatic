<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Automation\AppPayloadInstaller;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
use Throwable;

final class ApplyAppUpdate extends Command
{
    protected $signature = 'soundmatic:apply-app-update {zip : Path to SoundMatic-App-vX.Y.Z.zip}';

    protected $description = 'Apply an application-code update package and run its migrations';

    public function handle(): int
    {
        $zip = (string) $this->argument('zip');
        if (! is_file($zip)) {
            $this->error('Paket update tidak ditemukan.');

            return self::FAILURE;
        }

        $root = base_path();
        $updates = storage_path('app'.DIRECTORY_SEPARATOR.'updates');
        $stamp = now()->format('YmdHis').'-'.bin2hex(random_bytes(3));
        $stage = $updates.DIRECTORY_SEPARATOR.'staging-'.$stamp;
        $backup = $updates.DIRECTORY_SEPARATOR.'backup-'.$stamp;
        $from = (string) config('automation.app_version', '0.0.0');
        $installer = new AppPayloadInstaller($root);

        try {
            $to = $installer->stage($zip, $stage);
            $installer->apply($stage, $backup);
            $installer->clearBootstrapCache();
            $installer->setVersion($to);
        } catch (Throwable $error) {
            $this->error('Update gagal dipasang: '.$error->getMessage());
            $this->removeDirectory($stage);

            return self::FAILURE;
        }

        // Run migrations in a fresh PHP process so the new code is what executes them.
        $migrate = new Process([PHP_BINARY, $root.DIRECTORY_SEPARATOR.'artisan', 'migrate', '--force'], $root);
        $migrate->setTimeout(900)->run();
        if (! $migrate->isSuccessful()) {
            $this->error('Migrasi database gagal; file dikembalikan ke versi sebelumnya.');
            $this->error(trim($migrate->getErrorOutput() ?: $migrate->getOutput()));
            $this->restore($installer, $backup, $stage);

            return self::FAILURE;
        }

        $receipt = $updates.DIRECTORY_SEPARATOR.'update-completed.json';
        file_put_contents($receipt.'.tmp', json_encode([
            'status' => 'installed',
            'from' => $from,
            'to' => $to,
            'completed_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT));
        rename($receipt.'.tmp', $receipt);

        $this->removeDirectory($stage);
        $this->removeDirectory($backup);
        @unlink($zip);
        $this->info('Update '.$from.' → '.$to.' berhasil dipasang.');

        return self::SUCCESS;
    }

    private function restore(AppPayloadInstaller $installer, string $backup, string $stage): void
    {
        $installer->restore($backup);
        $this->removeDirectory($stage);
    }

    private function removeDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        // Best effort: Windows (antivirus, indexer) can hold files or a directory
        // for a moment, and leftover backup files must never fail a finished update.
        try {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($entries as $entry) {
                $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }
            for ($attempt = 0; $attempt < 10 && is_dir($path) && ! @rmdir($path); $attempt++) {
                usleep(300_000);
            }
        } catch (Throwable) {
            // The next update or a manual cleanup removes what is left.
        }
    }
}
