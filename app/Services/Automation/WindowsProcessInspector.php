<?php

namespace App\Services\Automation;

use App\Exceptions\ProcessInspectionUnavailable;
use Symfony\Component\Process\Process;

class WindowsProcessInspector
{
    public function read(): string
    {
        if (($native = $this->readNative()) !== null) return $native;
        $failures = [];
        foreach ($this->legacyCommands() as $command) {
            try {
                $process = new Process($command);
                $process->setTimeout(5)->run();
                if ($process->isSuccessful()) {
                    $output = $process->getOutput();
                    if (str_contains($output, "\0")) $output = mb_convert_encoding($output, 'UTF-8', 'UTF-16LE');
                    $output = str_replace(["\r", "\xEF\xBB\xBF"], '', $output);
                    if (preg_match('/^ProcessId=\d+$/m', $output)) return $output;
                }
                $failures[] = basename($command[0]).': exit '.($process->getExitCode() ?? 'unknown');
            } catch (\Throwable $error) {
                $failures[] = basename($command[0]).': '.get_class($error);
            }
        }
        throw new ProcessInspectionUnavailable('Daftar proses Windows tidak dapat dibaca melalui WMIC maupun WMI. Worker belum aman dihentikan. ['.implode('; ', $failures).']');
    }

    protected function legacyCommands(): array
    {
        $system = rtrim((string) (getenv('SystemRoot') ?: 'C:\\Windows'), '\\/').'/System32';
        return [
            [$system.'/wbem/wmic.exe', 'process', 'where', "(name='node.exe' or name='php.exe')", 'get', 'CommandLine,ProcessId', '/format:list'],
            [$system.'/cscript.exe', '//Nologo', '//U', resource_path('windows/process-snapshot.vbs')],
        ];
    }

    private function readNative(): ?string
    {
        $launcher = base_path('SoundMatic.exe');
        if (! is_file($launcher)) return null;
        $snapshot = storage_path('app/process-snapshot-'.bin2hex(random_bytes(12)).'.json');
        try {
            $process = new Process([$launcher, '--process-snapshot', $snapshot], base_path());
            $process->setTimeout(8)->run();
            if (! $process->isSuccessful() || ! is_file($snapshot)) return null;
            $data = json_decode(file_get_contents($snapshot), true, 512, JSON_THROW_ON_ERROR);
            if (($data['complete'] ?? false) !== true || ! is_array($data['processes'] ?? null)) return null;
            $output = '';
            foreach ($data['processes'] as $record) {
                if (! is_int($record['pid'] ?? null) || $record['pid'] < 1
                    || ! is_string($record['commandLine'] ?? null) || trim($record['commandLine']) === '') return null;
                // Keep one record per process even if an argument has newlines.
                $command = str_replace(["\r", "\n"], ' ', $record['commandLine']);
                $output .= "CommandLine={$command}\nProcessId={$record['pid']}\n\n";
            }
            return $output;
        } catch (\Throwable) {
            return null;
        } finally {
            if (is_file($snapshot)) @unlink($snapshot);
        }
    }
}
