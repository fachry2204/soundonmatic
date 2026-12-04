<?php

declare(strict_types=1);

namespace App\Services\Automation;

use RuntimeException;
use Symfony\Component\Process\Process;
use Illuminate\Support\Facades\Cache;

final class LocalSystemManager
{
    private ?string $processSnapshot = null;

    /** Display-only snapshot. Lifecycle actions continue to use fresh checks. */
    public function displayStatus(): array
    {
        return Cache::remember('soundmatic.system-display:'.md5(base_path()), 3, function () {
            try {
                return $this->status();
            } catch (\App\Exceptions\ProcessInspectionUnavailable $error) {
                // A monitoring failure must not take the dashboard down. Do
                // not reuse this partial result for lifecycle/update decisions.
                report($error);
                return [
                    'server' => $this->serverIsOnline(), 'worker' => $this->workerIsOnline(),
                    'release_workers' => null, 'status_workers' => null, 'reject_workers' => null,
                    'scheduler_workers' => null, 'queues_online' => null,
                    'worker_slots' => (int) config('automation.release_queue_workers', 3),
                    'browser_slots' => (int) config('automation.browser_concurrency', 3),
                    'status_error' => 'Status worker belum dapat diperiksa karena Windows tidak memberikan daftar proses. Jumlah worker belum diketahui. Halaman tetap dapat digunakan; update menunggu sampai penghentian worker dapat dipastikan.',
                ];
            }
        });
    }

    /** @return array{server: bool, worker: bool, release_workers: int, status_workers: int, reject_workers: int, scheduler_workers: int, queues_online: bool, worker_slots: int, browser_slots: int} */
    public function status(): array
    {
        $this->processSnapshot = null;
        $releaseWorkers = $this->queueWorkerCount('release-automation');
        $statusWorkers = $this->queueWorkerCount('status-checks');
        $rejectWorkers = $this->queueWorkerCount('soundfresh-rejects');

        $status = [
            'server' => $this->serverIsOnline(),
            'worker' => $this->workerIsOnline(),
            'release_workers' => $releaseWorkers,
            'status_workers' => $statusWorkers,
            'reject_workers' => $rejectWorkers,
            'scheduler_workers' => app()->environment('testing') || PHP_OS_FAMILY !== 'Windows' ? 0 : count($this->windowsSchedulerProcessIds()),
            'queues_online' => $releaseWorkers > 0 && $statusWorkers > 0,
            'worker_slots' => (int) config('automation.release_queue_workers', 3),
            'browser_slots' => (int) config('automation.browser_concurrency', 3),
        ];
        Cache::put('soundmatic.system-display:'.md5(base_path()), $status, 3);

        return $status;
    }

    /** @return array{server: bool, worker: bool, message: string} */
    public function start(): array
    {
        $this->assertUpdateNotRunning();
        if (app()->environment('testing')) {
            return [...$this->status(), 'message' => 'Worker tidak dinyalakan pada lingkungan pengujian.'];
        }

        if (! $this->serverIsOnline()) {
            $this->startServer();
        }
        if (! $this->workerIsOnline()) {
            $this->startWorker();
        }
        $this->startQueueWorkers();

        $deadline = microtime(true) + 10;
        do {
            usleep(200_000);
            $status = $this->status();
            if ($status['server'] && $status['worker'] && $status['queues_online']) {
                return [...$status, 'message' => 'Server, browser worker, dan queue worker berhasil dinyalakan.'];
            }
        } while (microtime(true) < $deadline);

        if (! $status['worker']) {
            $logsFile = storage_path('app/automation-worker.pid.logs.json');
            $logs = is_file($logsFile) ? json_decode((string) @file_get_contents($logsFile), true) : null;
            $errorFile = is_array($logs) ? ($logs['stderr'] ?? null) : null;
            if (is_string($errorFile) && is_file($errorFile)) {
                $handle = @fopen($errorFile, 'rb');
                if ($handle !== false) {
                    if (filesize($errorFile) > 16384) fseek($handle, -16384, SEEK_END);
                    $diagnostic = self::classifyWorkerStartupError((string) stream_get_contents($handle));
                    fclose($handle);
                    if ($diagnostic !== null) throw new RuntimeException($diagnostic);
                }
            }
        }
        throw new RuntimeException('Server, browser worker, atau queue worker belum merespons. Periksa storage/logs/app-service-error.log, automation-worker-error.log, dan release-worker.log.');
    }

    public static function classifyWorkerStartupError(string $log): ?string
    {
        return str_contains($log, 'ncrypto::CSPRNG')
            ? 'BROWSER_WORKER_CSPRNG_FAILED: Node.js gagal memulai generator angka acak kriptografis. Periksa keamanan dan layanan kriptografi Windows; jangan hapus sesi atau menonaktifkan keamanan.'
            : null;
    }

    /** Stop only the local browser worker process; the web server stays online. */
    public function stop(): array
    {
        $this->processSnapshot = null;
        if (app()->environment('testing')) {
            return [...$this->status(), 'message' => 'Worker tidak dihentikan pada lingkungan pengujian.'];
        }

        $stopped = false;
        foreach (['automation-worker.pid', 'automation-worker-desktop.pid'] as $name) {
            $pidFile = storage_path('app/'.$name);
            if (! is_file($pidFile)) continue;
            $pid = (int) trim((string) file_get_contents($pidFile));
            if ($pid > 0 && PHP_OS_FAMILY === 'Windows') {
                $commandLine = $this->windowsProcessCommandLine($pid);
                if (self::ownsBrowserWorkerCommand($commandLine, base_path())) {
                    $this->terminateWorkerProcess($pid);
                    $stopped = true;
                    @unlink($pidFile);
                }
            }
        }

        // A worker can outlive its PID file after a desktop restart. Stop any
        // remaining local SoundOn worker as well, without loading PowerShell
        // or touching unrelated Node services on the computer.
        if (PHP_OS_FAMILY === 'Windows') {
            foreach ($this->windowsBrowserWorkerProcessIds() as $processId) {
                $this->terminateWorkerProcess($processId);
                $stopped = true;
            }
        }

        return [...$this->status(), 'message' => $stopped ? 'Worker berhasil dihentikan.' : 'Worker sudah berhenti.'];
    }

    /** Start the durable Laravel queue workers used by collection, upload, verification, and checks. */
    public function startQueueWorkers(): void
    {
        $this->assertUpdateNotRunning();
        if (app()->environment('testing') || PHP_OS_FAMILY !== 'Windows') {
            return;
        }

        for ($slot = 0; $slot < min(3, (int) config('automation.release_queue_workers', 3)); $slot++) {
            $this->startQueueWorker('release-automation,default', 'release-worker.log', 'release-worker-error.log', $slot);
        }
        if ($this->queueWorkerCount('status-checks') === 0) {
            $this->startQueueWorker('status-checks', 'status-worker.log', 'status-worker-error.log');
        }
        if ($this->queueWorkerCount('soundfresh-rejects') === 0) {
            $this->startQueueWorker('soundfresh-rejects', 'reject-worker.log', 'reject-worker-error.log');
        }
    }

    /** Start a dedicated consumer so confirmed rejections never wait behind status scans. */
    public function startRejectionWorker(): void
    {
        $this->assertUpdateNotRunning();
        if (app()->environment('testing') || PHP_OS_FAMILY !== 'Windows') return;
        if (! $this->workerIsOnline()) {
            $this->startWorker();
            $deadline = microtime(true) + 10;
            while (! $this->workerIsOnline()) {
                if (microtime(true) >= $deadline) throw new RuntimeException('Browser worker belum siap mengirim Reject. Coba kembali.');
                usleep(200_000);
            }
        }
        if ($this->queueWorkerCount('soundfresh-rejects') === 0) {
            $this->startQueueWorker('soundfresh-rejects', 'reject-worker.log', 'reject-worker-error.log');
        }
    }

    /** Stop every local queue process for the requested queues, including an older process without a PID file. */
    public function stopQueueWorkers(?array $queues = null): void
    {
        $this->processSnapshot = null;
        if (app()->environment('testing') || PHP_OS_FAMILY !== 'Windows') {
            return;
        }

        foreach ($queues ?? ['release-automation', 'status-checks', 'soundfresh-rejects'] as $queue) {
            $pidFiles = [$this->queueWorkerPidFile((string) $queue)];
            if ($queue === 'release-automation') {
                $pidFiles[] = storage_path('app/release-queue-worker-2.pid');
                $pidFiles[] = storage_path('app/release-queue-worker-3.pid');
            }
            foreach ($pidFiles as $pidFile) if (is_file($pidFile)) {
                $pid = (int) trim((string) file_get_contents($pidFile));
                $command = $pid > 0 ? $this->windowsProcessCommandLine($pid) : '';
                if ($pid > 0 && self::ownsQueueWorkerCommand($command, base_path(), (string) $queue)) {
                    // The recorded PID supervises a child Artisan process.
                    // Stop its tree so the old child cannot retain the queue.
                    $this->terminateWorkerProcess($pid);
                    @unlink($pidFile);
                } elseif (trim($command) !== '') {
                    // PID reuse does not give us ownership of another app.
                    @unlink($pidFile);
                }
            }
            // A detached Artisan child can become orphaned from its recorded
            // supervisor PID. Terminate every exact queue process discovered
            // through WMIC so Stop followed by Ambil starts a clean consumer.
            foreach ($this->windowsQueueProcessIds((string) $queue) as $processId) {
                $this->terminateWorkerProcess($processId);
            }
        }
    }

    /** Stop the scheduler, browser, and all queue workers, preserving the web server. */
    public function stopAllWorkers(): array
    {
        $this->killFailures = [];
        $this->requestedStopPids = [];
        $this->stopScheduler();
        $this->stopQueueWorkers();
        $browser = $this->stop();
        $deadline = microtime(true) + 10;
        do {
            $status = $this->status();
            if (self::workersStopped($status) && ! $this->requestedPidsAlive()) break;
            usleep(200_000);
        } while (microtime(true) < $deadline);

        // The launcher did not end these in time: use the system tools as a last resort.
        foreach ($this->requestedStopPids as $pid) {
            if ($this->windowsProcessExists($pid)) $this->terminateWithSystemTools($pid);
        }
        $this->requestedStopPids = [];
        $status = $this->status();

        return [...$status, 'kill_failures' => $this->killFailures, 'message' => self::workersStopped($status)
            ? 'Browser worker dan seluruh queue worker berhasil dihentikan.'
            : 'Sebagian worker masih berhenti. '.$browser['message']];
    }

    public static function workersStopped(array $status): bool
    {
        if (! empty($status['status_error'])) return false;
        return ! ($status['worker'] ?? false) && ($status['release_workers'] ?? 0) === 0
            && ($status['status_workers'] ?? 0) === 0 && ($status['reject_workers'] ?? 0) === 0
            && ($status['scheduler_workers'] ?? 0) === 0;
    }

    /** @var list<int> PIDs handed to the desktop launcher for termination during the current stop. */
    private array $requestedStopPids = [];

    private function terminateWorkerProcess(int $pid): void
    {
        if ($this->requestLauncherStop($pid)) {
            $this->requestedStopPids[] = $pid;

            return;
        }
        $this->terminateWithSystemTools($pid);
    }

    /**
     * Ask the running desktop launcher to end the process. It uses the .NET kill that the installer
     * also uses, so the stop does not depend on taskkill or PowerShell. Returns false when no
     * launcher is running; its process snapshot is refreshed every 3 seconds.
     */
    private function requestLauncherStop(int $pid): bool
    {
        $snapshot = storage_path('app/process-snapshot.json');
        if (! is_file($snapshot) || time() - (int) filemtime($snapshot) > 15) {
            return false;
        }
        $file = storage_path('app/launcher-stop-request.json');
        $pids = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
        file_put_contents($file, json_encode(array_values(array_unique([...$pids, $pid]))), LOCK_EX);

        return true;
    }

    private function requestedPidsAlive(): bool
    {
        foreach ($this->requestedStopPids as $pid) {
            if ($this->windowsProcessExists($pid)) return true;
        }

        return false;
    }

    private function terminateWithSystemTools(int $pid): void
    {
        try {
            // Use the absolute System32 path: a bare name depends on PATH, which is not
            // always complete for processes started by the desktop launcher.
            $systemRoot = (string) (getenv('SystemRoot') ?: 'C:\\Windows');
            $taskkill = new Process([$systemRoot.'\\System32\\taskkill.exe', '/PID', (string) $pid, '/T', '/F']);
            $taskkill->setTimeout(10)->run();
            if ($taskkill->isSuccessful()) {
                return;
            }
            $reason = trim($taskkill->getErrorOutput() ?: $taskkill->getOutput());
            if (str_contains(strtolower($reason), 'not found') || str_contains(strtolower($reason), 'tidak ditemukan')) {
                return; // Already exited.
            }
            // Fall back to PowerShell when taskkill itself cannot run.
            $stop = new Process([$systemRoot.'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe', '-NoProfile', '-Command',
                'Stop-Process -Id '.(int) $pid.' -Force -ErrorAction SilentlyContinue']);
            $stop->setTimeout(10)->run();
            if (! $stop->isSuccessful() && $this->windowsProcessExists($pid)) {
                $this->killFailures[] = 'PID '.$pid.': '.$reason;
            }
        } catch (\Throwable $error) {
            // Continue stopping the other owned workers. Final live checks,
            // not a failed/timed-out helper, decide whether updating is safe.
            report($error);
            $this->killFailures[] = 'PID '.$pid.': '.$error->getMessage();
        }
    }

    /** @var list<string> Termination failures from the current stop, shown when an update is blocked. */
    private array $killFailures = [];

    private function windowsProcessExists(int $processId): bool
    {
        return trim($this->windowsProcessCommandLine($processId)) !== '';
    }

    private function workerIsOnline(): bool
    {
        $url = parse_url((string) config('automation.worker_url'));
        $host = (string) ($url['host'] ?? '127.0.0.1');
        $port = (int) ($url['port'] ?? 3100);
        $socket = @fsockopen($host, $port, $errorCode, $errorMessage, 0.35);
        if (! is_resource($socket)) {
            return false;
        }
        fclose($socket);

        return true;
    }

    private function serverIsOnline(): bool
    {
        $url = parse_url((string) config('automation.local_server_url'));
        $host = (string) ($url['host'] ?? '127.0.0.1');
        $port = (int) ($url['port'] ?? (($url['scheme'] ?? 'http') === 'https' ? 443 : 80));
        $socket = @fsockopen($host, $port, $errorCode, $errorMessage, 0.35);
        if (! is_resource($socket)) {
            return false;
        }
        fclose($socket);

        return true;
    }

    private function queueWorkerCount(string $queue): int
    {
        if (app()->environment('testing') || PHP_OS_FAMILY !== 'Windows') {
            return 0;
        }

        $pidFiles = [$this->queueWorkerPidFile($queue)];
        if ($queue === 'release-automation') {
            $pidFiles[] = storage_path('app/release-queue-worker-2.pid');
            $pidFiles[] = storage_path('app/release-queue-worker-3.pid');
        }
        $count = 0;
        foreach ($pidFiles as $pidFile) {
            if (! is_file($pidFile)) continue;
            $pid = (int) trim((string) file_get_contents($pidFile));
            if ($pid < 1) continue;
            if (self::ownsQueueWorkerCommand($this->windowsProcessCommandLine($pid), base_path(), $queue)) $count++;
        }
        return $count ?: ($this->windowsQueueProcessExists($queue) ? 1 : 0);
    }

    private function windowsQueueProcessExists(string $queue): bool
    {
        // Also find orphaned Artisan children without a surviving PID marker.
        // The WMI fallback does not require optional WMIC or PowerShell.
        return $this->windowsQueueProcessIds($queue) !== [];
    }

    private function windowsProcessCommandLine(int $processId): string
    {
        foreach (preg_split('/\n\s*\n/', $this->windowsProcessListing()) ?: [] as $record) {
            if (preg_match('/^ProcessId='.preg_quote((string) $processId, '/').'$/m', $record)
                && preg_match('/^CommandLine=(.*)$/m', $record, $command)) return $command[1];
        }
        return '';
    }

    private function windowsProcessListing(): string
    {
        if ($this->processSnapshot !== null) return $this->processSnapshot;
        return $this->processSnapshot = app(WindowsProcessInspector::class)->read();
    }

    public static function updateInProgress(): bool
    {
        $path = storage_path('app/updates/download.lock');
        if (! is_file($path)) return false;
        $handle = @fopen($path, 'c');
        if (! is_resource($handle)) return true;
        $available = flock($handle, LOCK_EX | LOCK_NB);
        if ($available) flock($handle, LOCK_UN);
        fclose($handle);
        return ! $available;
    }

    private function assertUpdateNotRunning(): void
    {
        if (self::updateInProgress()) throw new RuntimeException('Pembaruan sedang berlangsung. Worker tidak dinyalakan sampai proses update selesai.');
    }

    public static function ownsSchedulerCommand(string $command, string $root): bool
    {
        $command = strtolower(str_replace('\\', '/', $command));
        $root = strtolower(rtrim(str_replace('\\', '/', $root), '/'));
        return (str_contains($command, $root.'/artisan') || str_contains($command, $root.'/runtime/php/php.exe'))
            && preg_match('~(?:^|[\s"\'])schedule:(?:work|run)(?:[\s"\']|$)~', $command) === 1;
    }

    private function stopScheduler(): void
    {
        if (app()->environment('testing') || PHP_OS_FAMILY !== 'Windows') return;
        $this->processSnapshot = null;
        foreach ($this->windowsSchedulerProcessIds() as $pid) $this->terminateWorkerProcess($pid);
    }

    private function windowsSchedulerProcessIds(): array
    {
        $ids = [];
        foreach (preg_split('/\n\s*\n/', $this->windowsProcessListing()) ?: [] as $record) {
            if (preg_match('/^CommandLine=(.*)$/m', $record, $command)
                && preg_match('/^ProcessId=(\d+)$/m', $record, $pid)
                && self::ownsSchedulerCommand($command[1], base_path())) $ids[] = (int) $pid[1];
        }
        return $ids;
    }

    /** @return list<int> */
    private function windowsBrowserWorkerProcessIds(): array
    {
        $output = $this->windowsProcessListing();
        return self::ownedProcessIds($output, base_path());
    }

    /** @return list<int> */
    private function windowsQueueProcessIds(string $queue): array
    {
        $output = $this->windowsProcessListing();

        return self::ownedProcessIds($output, base_path(), $queue);
    }

    public static function ownsBrowserWorkerCommand(string $command, string $root): bool
    {
        $command = strtolower(str_replace('\\', '/', $command));
        $root = strtolower(rtrim(str_replace('\\', '/', $root), '/'));
        return str_contains($command, $root.'/automation-worker/dist/server.js')
            || (str_contains($command, $root.'/bootstrap/app.php') && str_contains($command, '--node-runner'))
            || (str_contains($command, $root.'/runtime/node/node.exe')
                && preg_match('~(?:^|[\s"\'])dist/server\.js(?:[\s"\']|$)~', $command) === 1);
    }

    public static function ownsQueueWorkerCommand(string $command, string $root, string $queue): bool
    {
        $command = strtolower(str_replace('\\', '/', $command));
        $root = strtolower(rtrim(str_replace('\\', '/', $root), '/'));
        if (! str_contains($command, $root.'/artisan')
            && ! (str_contains($command, $root.'/bootstrap/app.php') && str_contains($command, '--queue-runner'))) return false;
        if (! preg_match('~(?:^|[\s"\'])--queue=([^\s"\']+)~', $command, $match)) return false;
        return str_contains($command, 'queue:work') && in_array(strtolower($queue), explode(',', $match[1]), true);
    }

    public static function ownedProcessIds(string $output, string $root, ?string $queue = null): array
    {
        $ids = [];
        foreach (preg_split('/\n\s*\n/', trim(str_replace("\r", '', $output))) ?: [] as $record) {
            if (! preg_match('/^CommandLine=(.*)$/mi', $record, $command)
                || ! preg_match('/^ProcessId=(\d+)$/mi', $record, $pid)) continue;
            if ($queue === null ? self::ownsBrowserWorkerCommand($command[1], $root)
                : self::ownsQueueWorkerCommand($command[1], $root, $queue)) $ids[] = (int) $pid[1];
        }
        return array_values(array_unique($ids));
    }

    private function startQueueWorker(string $queue, string $outputLog, string $errorLog, int $slot = 0): void
    {
        $pidFile = $this->queueWorkerPidFile(str_contains($queue, 'release-automation') ? 'release-automation' : $queue);
        if ($slot > 0) $pidFile = storage_path('app/release-queue-worker-'.($slot + 1).'.pid');
        $this->startWindowsArtisanProcess(
            ['queue:work', 'database', '--queue='.$queue, '--sleep=2', '--tries=3', '--timeout=2700'],
            $pidFile,
            storage_path('logs/'.$outputLog),
            storage_path('logs/'.$errorLog),
        );
    }

    private function queueWorkerPidFile(string $queue): string
    {
        return storage_path('app/'.match ($queue) {
            'release-automation' => 'release-queue-worker.pid',
            'soundfresh-rejects' => 'reject-queue-worker.pid',
            default => 'status-queue-worker.pid',
        });
    }

    private function startWorker(): void
    {
        $directory = base_path('automation-worker');
        $entrypoint = $directory.DIRECTORY_SEPARATOR.'dist'.DIRECTORY_SEPARATOR.'server.js';
        if (! is_file($entrypoint)) {
            throw new RuntimeException('Build worker tidak ditemukan. Jalankan npm run build terlebih dahulu.');
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $node = (string) config('automation.node_binary', 'C:\\Program Files\\nodejs\\node.exe');
            $log = storage_path('logs/automation-worker.log');
            $pidFile = storage_path('app/automation-worker.pid');
            $this->startWindowsNodeProcess(
                $node,
                $directory,
                $pidFile,
                $log,
                storage_path('logs/automation-worker-error.log'),
            );

            return;
        }

        $process = new Process(['node', '--env-file=.env', 'dist/server.js'], $directory);
        $process->disableOutput();
        $process->setTimeout(null);
        $process->start();
    }

    private function startServer(): void
    {
        $url = parse_url((string) config('automation.local_server_url'));
        $host = (string) ($url['host'] ?? '127.0.0.1');
        $port = (int) ($url['port'] ?? 8000);
        $php = PHP_BINARY;
        $pidFile = storage_path('app/laravel-server.pid');
        $log = storage_path('logs/app-service.log');
        $errorLog = storage_path('logs/app-service-error.log');

        if (PHP_OS_FAMILY === 'Windows') {
            $this->startWindowsArtisanProcess(
                ['serve', '--host='.$host, '--port='.$port],
                $pidFile,
                $log,
                $errorLog,
            );

            return;
        }

        $process = new Process([$php, 'artisan', 'serve', '--host='.$host, '--port='.$port], base_path());
        $process->disableOutput();
        $process->setTimeout(null);
        $process->start();
    }

    /** @param array<int, string> $arguments */
    private function startWindowsArtisanProcess(array $arguments, string $pidFile, string $outputLog, string $errorLog): void
    {
        [$outputLog, $errorLog] = $this->uniqueWorkerLogs($pidFile, $outputLog, $errorLog);
        $this->startDetachedWindowsProcess(
            PHP_BINARY,
            [base_path('bootstrap/app.php'), '--queue-runner', $pidFile, ...$arguments],
            $outputLog,
            $errorLog,
        );
    }

    /**
     * Start a detached Windows process through PowerShell Start-Process. There is no batch
     * file and no cmd quoting, and a failure reports its own reason instead of a bare exit code.
     *
     * @param array<int, string> $arguments
     */
    private function startDetachedWindowsProcess(string $executable, array $arguments, string $outputLog, string $errorLog): void
    {
        $argumentLine = implode(' ', array_map(
            fn (string $value): string => '"'.str_replace('"', '\\"', $value).'"',
            $arguments,
        ));
        $script = 'Start-Process -FilePath '.$this->powerShellQuote($executable)
            .' -ArgumentList '.$this->powerShellQuote($argumentLine)
            .' -WindowStyle Hidden'
            .' -RedirectStandardOutput '.$this->powerShellQuote($outputLog)
            .' -RedirectStandardError '.$this->powerShellQuote($errorLog)
            .' -ErrorAction Stop';
        $encoded = base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'));
        $process = new Process([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-EncodedCommand', $encoded,
        ], base_path());
        $process->setTimeout(20)->run();
        if (! $process->isSuccessful()) {
            // Keep PowerShell's own reason so the operator sees it without opening the log.
            $reason = trim($process->getErrorOutput() ?: $process->getOutput());
            throw new RuntimeException('WINDOWS_LAUNCH_FAILED:'.basename($executable).': '
                .mb_substr($reason !== '' ? $reason : 'PowerShell keluar dengan kode '.$process->getExitCode(), 0, 400));
        }
    }

    private function powerShellQuote(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    private function startWindowsNodeProcess(string $node, string $directory, string $pidFile, string $outputLog, string $errorLog): void
    {
        [$outputLog, $errorLog] = $this->uniqueWorkerLogs($pidFile, $outputLog, $errorLog);
        $this->startDetachedWindowsProcess(
            PHP_BINARY,
            [base_path('bootstrap/app.php'), '--node-runner', $pidFile, $directory, $node],
            $outputLog,
            $errorLog,
        );
    }


    private function uniqueWorkerLogs(string $pidFile, string $outputLog, string $errorLog): array
    {
        // Windows redirection opens files before START executes. A surviving
        // child holding the old log therefore prevents the new command from
        // starting at all. Use separate files for every attempt, including
        // attempts made by the desktop host.
        $suffix = '-'.date('Ymd-His').'-'.bin2hex(random_bytes(8)).'.log';
        $logs = [preg_replace('/\\.log$/', '', $outputLog).$suffix, preg_replace('/\\.log$/', '', $errorLog).$suffix];
        file_put_contents($pidFile.'.logs.json', json_encode(['stdout' => $logs[0], 'stderr' => $logs[1]], JSON_THROW_ON_ERROR), LOCK_EX);
        return $logs;
    }

}
