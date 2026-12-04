<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Support\BugReportService;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class BugReportServiceTest extends TestCase
{
    public function test_sanitize_removes_secrets_emails_and_user_paths(): void
    {
        $clean = app(BugReportService::class)->sanitize('login fachry@example.com password=hunter2 Bearer abc.def-123 ghp_SECRETTOKEN42 C:\Users\Budi\AppData\x');

        $this->assertStringNotContainsString('fachry@example.com', $clean);
        $this->assertStringNotContainsString('hunter2', $clean);
        $this->assertStringNotContainsString('abc.def-123', $clean);
        $this->assertStringNotContainsString('SECRETTOKEN42', $clean);
        $this->assertStringNotContainsString('Budi', $clean);
        $this->assertStringContainsString('<EMAIL>', $clean);
    }

    public function test_submit_keeps_local_copy_and_builds_new_file_link_in_laporanbug(): void
    {
        $report = app(BugReportService::class)->submit('test', 'contoh error');

        $this->assertMatchesRegularExpression('/^BUG-\d{8}-\d{6}-[a-z0-9]{5}$/', $report['id']);
        $path = storage_path('app/bug-reports/'.$report['id'].'.md');
        $this->assertTrue(File::exists($path));
        $this->assertStringContainsString('contoh error', File::get($path));

        $url = $report['url'];
        $this->assertStringStartsWith('https://github.com/fachry2204/soundonmatic/new/main/LaporanBUG?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame($report['id'].'.md', $query['filename']);
        $this->assertStringContainsString('contoh error', $query['value']);
        File::delete($path);
    }
}
