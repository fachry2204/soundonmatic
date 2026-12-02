<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Automation\AppPayloadInstaller;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

final class AppPayloadInstallerTest extends TestCase
{
    private string $work;
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->work = sys_get_temp_dir().DIRECTORY_SEPARATOR.'appPayload-'.bin2hex(random_bytes(4));
        $this->root = $this->work.DIRECTORY_SEPARATOR.'install';
        $this->write('app/Old.php', 'old');
        $this->write('vendor/old.php', 'old-vendor');
        $this->write('.env', "APP_NAME=Soundfresh\nSOUNDMATIC_APP_VERSION=1.1.113\n");
        $this->write('storage/app/keep.txt', 'keep');
        $this->write('database/database.sqlite', 'db');
        $this->write('bootstrap/cache/packages.php', '<?php return [];');
    }

    protected function tearDown(): void
    {
        $this->remove($this->work);
        parent::tearDown();
    }

    public function test_replaces_code_folders_and_keeps_data(): void
    {
        $zip = $this->package(['manifest.json' => '{"version":"1.1.114"}', 'app/New.php' => 'new', 'vendor/new.php' => 'new-vendor']);
        $installer = new AppPayloadInstaller($this->root);
        $stage = $this->work.DIRECTORY_SEPARATOR.'stage';
        $backup = $this->work.DIRECTORY_SEPARATOR.'backup';

        $version = $installer->stage($zip, $stage);
        $installer->apply($stage, $backup);
        $installer->clearBootstrapCache();
        $installer->setVersion($version);

        $this->assertSame('1.1.114', $version);
        $this->assertFileExists($this->root.'/app/New.php');
        $this->assertFileDoesNotExist($this->root.'/app/Old.php');
        $this->assertFileExists($this->root.'/vendor/new.php');
        $this->assertFileDoesNotExist($this->root.'/vendor/old.php');
        $this->assertSame('keep', file_get_contents($this->root.'/storage/app/keep.txt'));
        $this->assertSame('db', file_get_contents($this->root.'/database/database.sqlite'));
        $this->assertStringContainsString('APP_NAME=Soundfresh', file_get_contents($this->root.'/.env'));
        $this->assertStringContainsString('SOUNDMATIC_APP_VERSION=1.1.114', file_get_contents($this->root.'/.env'));
        $this->assertFileDoesNotExist($this->root.'/bootstrap/cache/packages.php');
        $this->assertFileExists($backup.'/app/Old.php');
    }

    public function test_restore_puts_the_previous_code_back(): void
    {
        $zip = $this->package(['manifest.json' => '{"version":"1.1.114"}', 'app/New.php' => 'new']);
        $installer = new AppPayloadInstaller($this->root);
        $stage = $this->work.DIRECTORY_SEPARATOR.'stage';
        $backup = $this->work.DIRECTORY_SEPARATOR.'backup';
        $installer->stage($zip, $stage);
        $installer->apply($stage, $backup);

        $installer->restore($backup);

        $this->assertFileExists($this->root.'/app/Old.php');
        $this->assertFileDoesNotExist($this->root.'/app/New.php');
    }

    public function test_rejects_packages_with_unsafe_paths_or_no_version(): void
    {
        $installer = new AppPayloadInstaller($this->root);

        $unsafe = $this->package(['manifest.json' => '{"version":"1.1.114"}', '../evil.php' => 'x']);
        $this->expectException(RuntimeException::class);
        $installer->stage($unsafe, $this->work.DIRECTORY_SEPARATOR.'stage-a');
    }

    public function test_rejects_packages_without_a_valid_version(): void
    {
        $installer = new AppPayloadInstaller($this->root);
        $zip = $this->package(['manifest.json' => '{"version":"latest"}', 'app/New.php' => 'x']);
        $this->expectException(RuntimeException::class);
        $installer->stage($zip, $this->work.DIRECTORY_SEPARATOR.'stage-b');
    }

    private function package(array $files): string
    {
        $path = $this->work.DIRECTORY_SEPARATOR.'pkg-'.bin2hex(random_bytes(3)).'.zip';
        @mkdir($this->work, 0755, true);
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }

    private function write(string $relative, string $content): void
    {
        $path = $this->root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
        @mkdir(dirname($path), 0755, true);
        file_put_contents($path, $content);
    }

    private function remove(string $path): void
    {
        if (! file_exists($path)) {
            return;
        }
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path.DIRECTORY_SEPARATOR.$entry);
                }
            }
            rmdir($path);

            return;
        }
        unlink($path);
    }
}
