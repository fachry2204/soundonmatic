<?php

declare(strict_types=1);

namespace App\Services\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

// Writes a sanitized error report locally and builds a GitHub link that opens
// a new file in LaporanBUG/ pre-filled with it. The operator reviews and commits
// it with their own GitHub login, so no token is stored in the app.
class BugReportService
{
    private const LOG_TAIL_LINES = 300;
    // Keeps the pre-filled GitHub URL within browser limits.
    private const URL_BODY_LIMIT = 6000;

    /** @return array{id: string, url: string} */
    public function submit(string $source, string $message, array $context = []): array
    {
        $id = 'BUG-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(5));
        $body = $this->buildBody($id, $source, $message, $context);
        $localPath = storage_path('app/bug-reports/'.$id.'.md');
        File::ensureDirectoryExists(dirname($localPath));
        File::put($localPath, $body);

        return ['id' => $id, 'url' => $this->newFileUrl($id, $body)];
    }

    public function sanitize(string $text): string
    {
        $home = (string) getenv('USERPROFILE');
        if ($home !== '') {
            $text = str_ireplace($home, '<HOME>', $text);
        }
        $text = str_ireplace(base_path(), '<APP>', $text);
        $text = preg_replace('/([A-Za-z]:\\\\Users\\\\)[^\\\\\s"\']+/i', '$1<USER>', $text) ?? $text;
        $text = preg_replace('/\b(github_pat_|ghp_|gho_|ghs_)[A-Za-z0-9_]+/', '<TOKEN>', $text) ?? $text;
        $text = preg_replace('/(Bearer\s+)[A-Za-z0-9._\-]+/i', '$1<TOKEN>', $text) ?? $text;
        $text = preg_replace('/([\'"]?(?:password|passwd|secret|token|api[_-]?key|cookie|authorization)[\'"]?\s*[:=]\s*)[^\s,;"\'}]+/i', '$1<REDACTED>', $text) ?? $text;
        $text = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '<EMAIL>', $text) ?? $text;

        return $text;
    }

    private function newFileUrl(string $id, string $body): string
    {
        $repository = (string) config('automation.update_repository');
        $value = Str::limit($body, self::URL_BODY_LIMIT, "\n... (dipotong, lihat file lokal)");

        return 'https://github.com/'.$repository.'/new/main/LaporanBUG?'.http_build_query([
            'filename' => $id.'.md',
            'value' => $value,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private function buildBody(string $id, string $source, string $message, array $context): string
    {
        $lines = [
            '# '.$id,
            '',
            '- Waktu: '.now()->toIso8601String(),
            '- Sumber: '.$source,
            '- Versi aplikasi: '.config('automation.app_version'),
            '- Sistem: '.PHP_OS_FAMILY.' '.php_uname('r'),
            '- PHP: '.PHP_VERSION,
            '',
            '## Pesan error',
            '```',
            $this->sanitize($message),
            '```',
        ];
        if ($context !== []) {
            $lines[] = '';
            $lines[] = '## Konteks';
            $lines[] = '```json';
            $lines[] = $this->sanitize((string) json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $lines[] = '```';
        }
        $lines[] = '';
        $lines[] = '## Log terakhir (laravel.log)';
        $lines[] = '```';
        $lines[] = $this->sanitize($this->logTail());
        $lines[] = '```';

        return implode("\n", $lines)."\n";
    }

    private function logTail(): string
    {
        $path = storage_path('logs/laravel.log');
        if (! is_file($path)) {
            return '(log tidak ditemukan)';
        }
        $all = @file($path, FILE_IGNORE_NEW_LINES);

        return implode("\n", array_slice($all ?: [], -self::LOG_TAIL_LINES));
    }
}
