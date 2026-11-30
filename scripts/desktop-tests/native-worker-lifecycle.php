<?php
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$app->setBasePath($argv[1]);
$app->useStoragePath($argv[1].'/storage');
$app->detectEnvironment(fn () => 'local');
config(['cache.default' => 'array', 'diagnostics.enabled' => false,
    'automation.worker_url' => 'http://127.0.0.1:'.$argv[2],
    'automation.node_binary' => $argv[1].'/runtime/node/node.exe']);
$listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!$listener) throw new RuntimeException($error);
config(['automation.local_server_url' => 'http://'.stream_socket_get_name($listener, false)]);
$app->instance(App\Services\Automation\WindowsProcessInspector::class, new class extends App\Services\Automation\WindowsProcessInspector {
    protected function legacyCommands(): array { throw new LogicException('WMI/WMIC must not be invoked in this test'); }
});
$system = app(App\Services\Automation\LocalSystemManager::class);
try {
    $stopped = $system->stopAllWorkers();
    if (!App\Services\Automation\LocalSystemManager::workersStopped($stopped)) throw new RuntimeException('Initial stop failed');
    $started = $system->start();
    if (!$started['worker'] || $started['release_workers'] !== 3 || $started['status_workers'] !== 1 || $started['reject_workers'] !== 1)
        throw new RuntimeException('Start failed: '.json_encode($started));
    $system->stopQueueWorkers(['release-automation']);
    $remaining = $system->status();
    if ($remaining['release_workers'] !== 0 || $remaining['status_workers'] !== 1 || $remaining['reject_workers'] !== 1)
        throw new RuntimeException('Collection queue reset affected another queue');
    $system->startQueueWorkers();
    $deadline = microtime(true) + 8;
    do { usleep(200000); $restarted = $system->status(); } while ($restarted['release_workers'] !== 3 && microtime(true) < $deadline);
    if ($restarted['release_workers'] !== 3) throw new RuntimeException('Collection queue restart failed');
    echo json_encode(['native_only' => true, 'start' => $started, 'collection_restart' => $restarted], JSON_THROW_ON_ERROR);
} finally {
    $system->stopAllWorkers();
    fclose($listener);
}
