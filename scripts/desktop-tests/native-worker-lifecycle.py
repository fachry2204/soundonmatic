from pathlib import Path
import json, os, shutil, socket, subprocess, time

root = Path.cwd()
fixture = root / 'storage/app/testing/native-worker-fixture with spaces'
other = root / 'storage/app/testing/native-worker-unrelated Ω test'
assert fixture.resolve().is_relative_to((root / 'storage/app/testing').resolve())
for path in [fixture / 'storage/app', fixture / 'runtime/node', fixture / 'automation-worker/dist', fixture / 'resources/windows', other]:
    path.mkdir(parents=True, exist_ok=True)
shutil.copyfile(root/'resources/windows/process-snapshot.vbs', fixture/'resources/windows/process-snapshot.vbs')
node = fixture / 'runtime/node/node.exe'
shutil.copyfile('C:/Program Files/nodejs/node.exe', node)
script = "<?php while (true) { usleep(100000); }"
(fixture / 'artisan').write_text(script)
(other / 'artisan').write_text(script)
(fixture / 'automation-worker/dist/server.js').write_text("import http from 'node:http'; http.createServer((req,res)=>res.end('ok')).listen(Number(process.argv[2]),'127.0.0.1')")
with socket.socket() as sock:
    sock.bind(('127.0.0.1', 0))
    port = sock.getsockname()[1]
# Fresh desktop helper and actual queue/browser supervisor; no application data.
desktop_directory = Path(os.environ.get('SOUNDMATIC_NATIVE_DESKTOP_DIRECTORY', str(root/'storage/app/testing/native-inspector-desktop')))
for item in desktop_directory.iterdir():
    if item.is_file(): shutil.copyfile(item, fixture/item.name)
(fixture/'bootstrap').mkdir(exist_ok=True)
(fixture/'storage/logs').mkdir(exist_ok=True)
shutil.copyfile(root/'bootstrap/app.php', fixture/'bootstrap/app.php')
(fixture/'automation-worker/.env').write_text('WORKER_PORT='+str(port)+'\n')
(fixture/'automation-worker/dist/server.js').write_text("import http from 'node:http'; http.createServer((req,res)=>res.end('ok')).listen(Number(process.argv[2]||process.env.WORKER_PORT),'127.0.0.1')")
children = []
try:
    for queue, marker in [('release-automation','release-queue-worker.pid'), ('status-checks','status-queue-worker.pid'), ('soundfresh-rejects','reject-queue-worker.pid'), ('scheduler','desktop-scheduler.pid')]:
        args = ['schedule:work'] if queue == 'scheduler' else ['queue:work','--queue='+queue]
        child = subprocess.Popen(['D:/xampp/php/php.exe','-n',str(fixture/'artisan'),*args], creationflags=subprocess.CREATE_NO_WINDOW)
        children.append(child)
        (fixture/'storage/app'/marker).write_text(str(child.pid))
    child = subprocess.Popen([str(node),'dist/server.js',str(port)],cwd=fixture/'automation-worker',stderr=subprocess.PIPE,stdout=subprocess.PIPE,creationflags=subprocess.CREATE_NO_WINDOW)
    children.append(child)
    (fixture/'storage/app/automation-worker-desktop.pid').write_text(str(child.pid))
    outsider = subprocess.Popen(['D:/xampp/php/php.exe','-n',str(other/'artisan'),'queue:work','--queue=release-automation'],creationflags=subprocess.CREATE_NO_WINDOW)
    children.append(outsider)
    (fixture/'storage/app/release-queue-worker-2.pid').write_text(str(outsider.pid))
    for attempt in range(150):
        try:
            with socket.create_connection(('127.0.0.1',port),timeout=.2): break
        except OSError:
            if child.poll() is not None:
                raise RuntimeError('Fixture Node exited: '+child.stderr.read().decode(errors='replace')[-2000:])
            time.sleep(.1)
    else: raise RuntimeError('Isolated browser fixture did not start within 15 seconds')
    result = subprocess.run(['D:/xampp/php/php.exe',str(root/'scripts/desktop-tests/native-worker-lifecycle.php'),str(fixture),str(port)],cwd=root,capture_output=True,text=True,timeout=90)
    assert result.returncode == 0, result.stderr
    assert result.stdout.lstrip().startswith('{'), result.stdout[-2500:]
    status = json.loads(result.stdout)
    assert status['native_only'] is True,status
    assert status['collection_restart']['release_workers'] == 3,status
    assert all(p.poll() is not None for p in children[:-1]), 'An owned test process survived'
    assert outsider.poll() is None, 'Unrelated test process was stopped'
    print('Native lifecycle passed with WMI/WMIC forbidden: start, stop, collection queue restart; desktop browser, scheduler and all 3 owned queues stopped; unrelated queue preserved despite a reused PID marker')
    print(json.dumps(status))
finally:
    for child in children:
        if child.poll() is None: child.kill()
        child.wait(timeout=5)
    node.unlink(missing_ok=True)
