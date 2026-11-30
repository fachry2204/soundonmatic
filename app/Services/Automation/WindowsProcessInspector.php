<?php

namespace App\Services\Automation;

use App\Exceptions\ProcessInspectionUnavailable;
use Symfony\Component\Process\Process;

class WindowsProcessInspector
{
    public function read(): string
    {
        // Do not depend on the user's PATH including System32 or WBEM.
        $system = rtrim((string) (getenv('SystemRoot') ?: 'C:\\Windows'), '\\/').'/System32';
        $commands = [
            [$system.'/wbem/wmic.exe', 'process', 'where', "(name='node.exe' or name='php.exe')", 'get', 'CommandLine,ProcessId', '/format:list'],
            [$system.'/cscript.exe', '//Nologo', '//U', resource_path('windows/process-snapshot.vbs')],
        ];
        $failures = [];
        foreach ($commands as $command) {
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
}
