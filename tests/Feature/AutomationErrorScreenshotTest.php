<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Automation\ReadableReleaseError;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AutomationErrorScreenshotTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = 'UI_INTERACTION_TIMEOUT — Tampilan Aggregator belum merespons. Langkah terakhir di Aggregator: monetization. Screenshot worker: Aggregator-draft-error-1796166641937.png. Antrean dilanjutkan.';

    public function test_reads_failed_step_and_screenshot_name_from_the_stored_error(): void
    {
        $this->assertSame('monetization', ReadableReleaseError::failedStep(self::MESSAGE));
        $this->assertSame('Aggregator-draft-error-1796166641937.png', ReadableReleaseError::screenshotFile(self::MESSAGE));
    }

    public function test_step_with_colon_is_kept_intact(): void
    {
        $message = 'SOUNDON_UI_CHANGED:x. Langkah terakhir di SoundOn: choice:Explicit. Screenshot worker: soundon-draft-error-1.png.';
        $this->assertSame('choice:Explicit', ReadableReleaseError::failedStep($message));
    }

    public function test_messages_without_location_return_null(): void
    {
        $this->assertNull(ReadableReleaseError::failedStep('Koneksi terputus.'));
        $this->assertNull(ReadableReleaseError::screenshotFile('Koneksi terputus.'));
    }

    public function test_serves_only_png_files_from_the_worker_screenshot_folder(): void
    {
        $this->seed(AccessControlSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin);

        $directory = base_path('automation-worker/storage/screenshots');
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        $name = 'test-screenshot-'.uniqid().'.png';
        file_put_contents($directory.DIRECTORY_SEPARATOR.$name, 'png-bytes');

        try {
            $this->get(route('automation.screenshots.show', $name))
                ->assertOk()
                ->assertHeader('Content-Type', 'image/png');
            $this->get(route('automation.screenshots.show', 'secret.txt'))->assertNotFound();
            $this->get(route('automation.screenshots.show', 'missing.png'))->assertNotFound();
        } finally {
            @unlink($directory.DIRECTORY_SEPARATOR.$name);
        }
    }
}
