<?php

declare(strict_types=1);

namespace App\Livewire\Automation;

use App\Actions\Automation\StopAutomationForUpdate;
use App\Services\Automation\LocalSystemManager;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class ApplicationUpdate extends Component
{
    #[Locked]
    public bool $popup = false;

    #[Locked]
    public bool $showPopup = false;

    #[Locked]
    public bool $showCheckResult = false;

    #[Locked]
    public bool $checkFailed = false;

    public function checkUpdateManually(): void
    {
        $this->checkForUpdate();
        $this->showCheckResult = true;
    }

    public function closeCheckResult(): void
    {
        $this->showCheckResult = false;
    }

    #[Locked]
    public ?string $updatedFrom = null;

    #[Locked]
    public ?string $completionId = null;

    public ?string $message = null;

    #[Locked]
    public string $currentVersion = '';

    #[Locked]
    public ?string $latestVersion = null;

    #[Locked]
    public ?string $latestTag = null;

    #[Locked]
    public ?string $releaseUrl = null;

    /** What changed in the latest release, from the GitHub release notes. */
    #[Locked]
    public ?string $releaseNotes = null;

    #[Locked]
    public ?string $installerName = null;

    #[Locked]
    public ?string $installerUrl = null;

    #[Locked]
    public bool $updateAvailable = false;

    #[Locked]
    public bool $installStarted = false;

    public function mount(bool $popup = false): void
    {
        $this->popup = $popup;
        $environmentVersion = $this->normalizeVersion((string) config('automation.app_version', '1.1.40'));
        $bundledVersion = $this->normalizeVersion((string) config('automation.bundled_app_version', $environmentVersion));

        $this->currentVersion = version_compare($bundledVersion, $environmentVersion, '>')
            ? $bundledVersion
            : $environmentVersion;
        $this->readUpdateCompletion();
    }

    public function checkForUpdate(bool $automatic = false): void
    {
        Gate::authorize('sessions.manage');
        $this->checkFailed = false;
        $repository = (string) config('automation.update_repository', 'fachry2204/soundonmatic');
        try {
            $fetch = fn () => Http::acceptJson()
                ->withHeaders(['User-Agent' => 'SoundMatic-Updater'])
                ->connectTimeout(5)->timeout(15)
                ->get("https://api.github.com/repos/{$repository}/releases/latest")
                ->throw()
                ->json();
            $release = $automatic
                ? Cache::remember('soundmatic-release:'.$repository, 60, $fetch)
                : $fetch();
            if (! is_array($release)) {
                throw new \RuntimeException('Respons update tidak valid.');
            }
        } catch (Throwable $error) {
            $this->checkFailed = true;
            $this->message = 'Gagal cek update dari GitHub. Periksa koneksi internet lalu coba lagi.';
            $this->updateAvailable = false;

            return;
        }

        $this->latestTag = (string) ($release['tag_name'] ?? '');
        $this->releaseUrl = (string) ($release['html_url'] ?? '');
        $this->releaseNotes = $this->releaseNotesText($release['body'] ?? null);
        $asset = collect($release['assets'] ?? [])->first(function (array $asset): bool {
            $name = (string) ($asset['name'] ?? '');

            return str_ends_with(strtolower($name), '.exe') && str_contains(strtolower($name), 'setup');
        });
        $this->installerName = $asset ? (string) ($asset['name'] ?? '') : null;
        $this->installerUrl = $asset ? (string) ($asset['browser_download_url'] ?? '') : null;
        $digest = $asset['digest'] ?? null;
        $this->assetDigest = is_string($digest) && preg_match('/^sha256:[a-f0-9]{64}$/', $digest) ? $digest : null;
        $this->latestVersion = $this->extractVersion($this->latestTag)
            ?? $this->extractVersion((string) $this->installerName)
            ?? '0.0.0';
        // An old installer attached to a new tag must never be installed.
        $expectedName = 'SoundMatic-Setup-v'.$this->latestVersion.'.exe';
        $prefix = "https://github.com/{$repository}/releases/download/";
        if ($this->installerName !== $expectedName || ! str_starts_with((string) $this->installerUrl, $prefix)
            || basename((string) parse_url((string) $this->installerUrl, PHP_URL_PATH)) !== $expectedName) {
            $this->installerUrl = null;
        }
        // A code-only package (SoundMatic-App-vX.Y.Z.zip) avoids the full installer when the release has one.
        $payloadName = 'SoundMatic-App-v'.$this->latestVersion.'.zip';
        $payload = collect($release['assets'] ?? [])->first(fn (array $asset): bool => ($asset['name'] ?? null) === $payloadName);
        $payloadUrl = (string) ($payload['browser_download_url'] ?? '');
        $payloadDigest = $payload['digest'] ?? null;
        $validPayload = $payload !== null && str_starts_with($payloadUrl, $prefix)
            && basename((string) parse_url($payloadUrl, PHP_URL_PATH)) === $payloadName;
        $this->payloadName = $validPayload ? $payloadName : null;
        $this->payloadUrl = $validPayload ? $payloadUrl : null;
        $this->payloadDigest = $validPayload && is_string($payloadDigest) && preg_match('/^sha256:[a-f0-9]{64}$/', $payloadDigest)
            ? $payloadDigest : null;
        $this->updateAvailable = version_compare($this->latestVersion, $this->currentVersion, '>');
        if (! $this->updateAvailable && $this->popup) {
            $this->showPopup = false;
        }
        if ($this->popup && $this->updateAvailable
            && (! $automatic || session('soundmatic.update-dismissed') !== $this->latestVersion
                || session('soundmatic.update-dismissed-session', 'web') !== Cache::get('soundmatic.desktop-session', 'web'))) {
            $this->showPopup = true;
        }

        if (! $this->updateAvailable) {
            $this->message = 'Aplikasi sudah versi terbaru.';

            return;
        }
        $this->message = $this->installerUrl || $this->payloadUrl
            ? 'Update tersedia: '.$this->latestTag
            : 'Update tersedia: '.$this->latestTag.', tetapi file update tidak ditemukan di GitHub Release.';
    }

    public function downloadAndInstall(): void
    {
        Gate::authorize('sessions.manage');
        // Never trust a URL or version hydrated from the browser.
        $this->mount($this->popup);
        $this->checkForUpdate();
        $usePayload = filled($this->payloadUrl) && filled($this->payloadName);
        if (! $this->updateAvailable || (! $usePayload && (blank($this->installerUrl) || blank($this->installerName)))) {
            $this->message = 'Cek update terlebih dahulu. File update GitHub Release belum tersedia.';

            return;
        }
        $downloadUrl = $usePayload ? (string) $this->payloadUrl : (string) $this->installerUrl;
        $downloadName = $usePayload ? (string) $this->payloadName : (string) $this->installerName;
        $expectedDigest = $usePayload ? $this->payloadDigest : $this->assetDigest;

        $lock = null;
        $restartWorkers = false;
        try {
            if (! app()->runningUnitTests()) {
                set_time_limit(1900);
            }
            $directory = storage_path('app/updates');
            if (! is_dir($directory)) {
                mkdir($directory, 0755, true);
            }
            $lock = fopen($directory.DIRECTORY_SEPARATOR.'download.lock', 'c');
            if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException('Update sedang diunduh di jendela lain.');
            }
            if (! $this->stopWorkersForUpdate()) {
                return;
            }
            $path = $directory.DIRECTORY_SEPARATOR.basename($downloadName);
            // The partial file is kept across failures so the next attempt resumes it.
            $temporaryPath = $path.'.part';
            $this->downloadInstaller($downloadUrl, $temporaryPath);
            if (! is_file($temporaryPath) || (! app()->runningUnitTests() && filesize($temporaryPath) < 10_000_000)) {
                throw new \RuntimeException('File update tidak lengkap.');
            }
            // GitHub's asset digest protects against an incomplete/corrupt download.
            // Use the digest from fresh metadata, not an older startup cache.
            $digest = $expectedDigest;
            if ($digest && ! hash_equals(substr($digest, 7), hash_file('sha256', $temporaryPath))) {
                // A checksum mismatch means the partial file is unusable; start over next time.
                @unlink($temporaryPath);
                throw new \RuntimeException('Checksum pembaruan tidak cocok.');
            }
            if (! rename($temporaryPath, $path)) {
                throw new \RuntimeException('File update tidak dapat disiapkan.');
            }
            // Keep the update lock while verifying the final shutdown so no
            // dashboard or automatic launcher can restart a worker here.
            if (! $this->stopWorkersForUpdate()) return;
        } catch (Throwable $error) {
            report($error);
            $this->message = 'Gagal download installer update: '.$this->downloadFailureReason($error)
                .' Tekan Update Sistem lagi; unduhan yang sudah masuk akan dilanjutkan.';
            $restartWorkers = true;
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        if ($restartWorkers) {
            // Workers were stopped before the download. Bring them back now that the
            // update lock is released, so a failed update does not leave SoundMatic idle.
            $this->restartWorkersAfterFailedUpdate();

            return;
        }

        if (PHP_OS_FAMILY === 'Windows' && ! app()->runningUnitTests()) {
            // PHP runs as a child service of the desktop host. Hand the installer
            // path to WebView2 so the desktop process can launch it independently
            // and close itself immediately. Launching from this short-lived HTTP
            // request can dispose the child before its detached bootstrap runs.
            $this->installStarted = true;
            $this->message = 'Installer update v'.$this->latestVersion.' siap dijalankan. SoundMatic akan ditutup, diperbarui, lalu dibuka kembali.';
            $this->dispatch('soundmatic-update-ready', path: $path);

            return;
        }

        $this->message = 'Installer update v'.$this->latestVersion.' berhasil didownload. Jalankan file installer untuk menyelesaikan update.';
    }

    public function render()
    {
        return view('livewire.automation.application-update');
    }

    /**
     * Download the installer in resumable attempts. A dropped connection keeps the
     * bytes already received, and the next attempt asks GitHub only for the rest.
     */
    private function downloadInstaller(string $url, string $temporaryPath): void
    {
        $maxAttempts = 3;
        for ($attempt = 1; ; $attempt++) {
            if (! app()->runningUnitTests()) {
                set_time_limit(1900);
            }
            $offset = is_file($temporaryPath) ? (int) filesize($temporaryPath) : 0;
            $segment = $temporaryPath.'.segment';
            @unlink($segment);
            $headers = ['User-Agent' => 'SoundMatic-Updater'];
            if ($offset > 0) {
                $headers['Range'] = 'bytes='.$offset.'-';
            }
            // Guzzle reports the status before the body is written, so a dropped
            // connection can still tell whether the partial bytes are usable.
            $status = null;
            try {
                $response = Http::withHeaders($headers)
                    ->withOptions([
                        'sink' => $segment,
                        'on_headers' => function (ResponseInterface $headers) use (&$status): void {
                            $status = $headers->getStatusCode();
                        },
                    ])
                    ->timeout(1800)
                    ->get($url);
                $status = $response->status();
                $response->throw();
                $this->completeSegment($segment, $temporaryPath, $status, $offset);

                return;
            } catch (Throwable $error) {
                if ($status === 416) {
                    // The partial file no longer matches GitHub's copy; restart it.
                    @unlink($temporaryPath);
                }
                $this->keepSegment($segment, $temporaryPath, $status, $offset);
                $retryable = $error instanceof ConnectionException
                    || $status === 416
                    || ($error instanceof RequestException && $error->response->serverError());
                if (! $retryable || $attempt >= $maxAttempts) {
                    throw $error;
                }
                if (! app()->runningUnitTests()) {
                    sleep(min(15, 5 * $attempt));
                }
            }
        }
    }

    private function completeSegment(string $segment, string $temporaryPath, ?int $status, int $offset): void
    {
        if ($offset > 0 && $status === 206) {
            $this->appendSegment($segment, $temporaryPath);

            return;
        }
        // Full response (or GitHub ignored Range): the segment is the whole file.
        @unlink($temporaryPath);
        if (! is_file($segment) || ! rename($segment, $temporaryPath)) {
            throw new \RuntimeException('File update tidak dapat disiapkan.');
        }
    }

    /** Keep whatever a failed attempt received, but only when it can be continued safely. */
    private function keepSegment(string $segment, string $temporaryPath, ?int $status, int $offset): void
    {
        if (! is_file($segment)) {
            return;
        }
        if ($status === 206 && $offset > 0) {
            $this->appendSegment($segment, $temporaryPath);
        } elseif ($status === 200) {
            @unlink($temporaryPath);
            @rename($segment, $temporaryPath);
        }
        @unlink($segment);
    }

    private function appendSegment(string $segment, string $temporaryPath): void
    {
        $in = fopen($segment, 'rb');
        $out = fopen($temporaryPath, 'ab');
        if ($in === false || $out === false) {
            throw new \RuntimeException('File update tidak dapat disiapkan.');
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        @unlink($segment);
    }

    private function downloadFailureReason(Throwable $error): string
    {
        if ($error instanceof ConnectionException) {
            return 'Koneksi ke GitHub terputus atau melewati batas waktu.';
        }
        if ($error instanceof RequestException) {
            return 'GitHub menolak unduhan (HTTP '.$error->response->status().').';
        }
        if ($error instanceof \RuntimeException) {
            return $error->getMessage();
        }

        return 'Kesalahan tak terduga di server; detail ada di log aplikasi.';
    }

    private function restartWorkersAfterFailedUpdate(): void
    {
        try {
            app(LocalSystemManager::class)->start();
        } catch (Throwable $error) {
            report($error);
        }
    }

    /** Plain-text release notes, trimmed so a long changelog cannot flood the dialog. */
    private function releaseNotesText(mixed $body): ?string
    {
        if (! is_string($body)) {
            return null;
        }
        $text = trim(str_replace(["\r\n", "\r"], "\n", strip_tags($body)));
        if ($text === '') {
            return null;
        }

        return mb_strlen($text) > 1200 ? rtrim(mb_substr($text, 0, 1200)).'…' : $text;
    }

    private function extractVersion(?string $value): ?string
    {
        if (preg_match('/(?:^|[^0-9])v?(\d+\.\d+\.\d+)(?:[^0-9]|$)/i', (string) $value, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    private function normalizeVersion(string $version): string
    {
        return $this->extractVersion($version) ?? '0.0.0';
    }

    private ?string $assetDigest = null;

    /** Code-only package for the latest release, when it is present and valid. */
    private ?string $payloadName = null;
    private ?string $payloadUrl = null;
    private ?string $payloadDigest = null;

    /**
     * The installer was downloaded, but the browser page has no desktop bridge to
     * hand it to SoundMatic.exe (for example when the app is opened in a normal
     * browser). Re-enable the button and say what to do instead of stalling silently.
     */
    public function updateHandoffFailed(): void
    {
        Gate::authorize('sessions.manage');
        $this->installStarted = false;
        $this->message = 'Update belum bisa dipasang dari browser. Buka Soundfresh lewat aplikasi desktop SoundMatic, lalu tekan Update Sistem lagi. Installer sudah diunduh dan tidak perlu diunduh ulang.';
    }

    public function dismissPopup(): void
    {
        Gate::authorize('sessions.manage');
        $this->showPopup = false;
        // Derive dismissal keys from trusted data, not editable Livewire properties.
        if ($this->latestVersion) {
            session()->put('soundmatic.update-dismissed', $this->latestVersion);
            session()->put('soundmatic.update-dismissed-session', Cache::get('soundmatic.desktop-session', 'web'));
        } elseif ($this->completionId) {
            session()->put('soundmatic.update-completed', $this->completionId);
        }
    }

    private function readUpdateCompletion(): void
    {
        $this->updatedFrom = null;
        $this->completionId = null;
        $path = storage_path('app/updates/update-completed.json');
        $receipt = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($receipt) || ($receipt['status'] ?? '') !== 'installed'
            || ($receipt['to'] ?? '') !== $this->currentVersion
            || ! preg_match('/^\d+\.\d+\.\d+$/', (string) ($receipt['from'] ?? ''))
            || ! version_compare($receipt['from'], $this->currentVersion, '<')) {
            return;
        }
        $completionId = hash('sha256', json_encode($receipt));
        if (session('soundmatic.update-completed') !== $completionId) {
            $this->completionId = $completionId;
            $this->updatedFrom = $receipt['from'];
        }
    }

    private function stopWorkersForUpdate(): bool
    {
        try {
            app(StopAutomationForUpdate::class)->handle(app(LocalSystemManager::class));

            return true;
        } catch (Throwable $error) {
            report($error);
            $this->message = 'Update belum dapat dilanjutkan karena worker gagal dihentikan. Klik Update Sistem untuk mencoba kembali.';
            if ($error instanceof \RuntimeException && str_starts_with($error->getMessage(), 'Worker masih aktif:')) {
                $this->message = 'Update belum dapat dilanjutkan. '.$error->getMessage()
                    .' Tutup Soundfresh sepenuhnya, buka kembali, lalu coba Update Sistem. Database dan sesi login tidak dihapus.';
            }

            return false;
        }
    }
}
