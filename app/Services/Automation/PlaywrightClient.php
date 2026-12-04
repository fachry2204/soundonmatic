<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Exceptions\WorkerStepFailure;
use App\Models\AutomationAccount;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class PlaywrightClient
{
    public function validateSession(string $platform, ?array $state): array
    {
        return $this->post('/v1/sessions/validate', ['platform' => $platform, 'session_state' => $state]);
    }

    public function login(string $platform, string $email, string $password): array
    {
        return $this->post('/v1/sessions/login', ['platform' => $platform, 'email' => $email, 'password' => $password]);
    }

    public function pending(?int $limit = null, ?array $sessionState = null, bool $includeMultiTrack = false): array
    {
        return $this->post('/v1/soundfresh/pending', [
            'action' => 'list_pending_releases',
            'session_state' => $sessionState,
            'options' => ['max_items' => $limit, 'include_multi_track' => $includeMultiTrack],
        ])['items'] ?? [];
    }

    public function soundonDraftInventory(?array $sessionState = null): array
    {
        return (array) ($this->post('/v1/soundon/drafts/inventory', ['session_state' => $sessionState])['drafts'] ?? []);
    }

    public function deleteSoundonDraft(string $draftId, string $title, ?array $sessionState = null): array
    {
        return $this->post('/v1/soundon/drafts/delete-one', [
            'draft_id' => $draftId, 'title' => $title, 'session_state' => $sessionState,
        ]);
    }

    public function protectedSoundfreshScans(?array $sessionState = null): array
    {
        return (array) ($this->post('/v1/soundfresh/protected-scan', ['session_state' => $sessionState])['scans'] ?? []);
    }

    public function underReview(?int $limit = null, ?array $sessionState = null): array
    {
        return $this->post('/v1/soundfresh/pending', [
            'action' => 'list_under_review_releases',
            'session_state' => $sessionState,
            'options' => ['max_items' => $limit, 'include_multi_track' => true, 'release_status' => 'under_review'],
        ])['items'] ?? [];
    }

    public function soundOnReviewLastUpdated(array $items, ?array $sessionState = null): array
    {
        return $this->post('/v1/soundon/reviews', [
            'items' => $items,
            'session_state' => $sessionState,
        ])['matches'] ?? [];
    }

    public function uploading(?int $limit = null, ?array $sessionState = null): array
    {
        return $this->post('/v1/soundfresh/pending', [
            'action' => 'list_uploading_releases',
            'session_state' => $sessionState,
            'options' => ['max_items' => $limit, 'include_multi_track' => true, 'release_status' => 'uploading'],
        ])['items'] ?? [];
    }

    public function allSoundfreshReleases(?int $limit = null, ?array $sessionState = null): array
    {
        return $this->post('/v1/soundfresh/pending', [
            'action' => 'list_all_releases',
            'session_state' => $sessionState,
            'options' => ['max_items' => $limit, 'include_multi_track' => true, 'release_status' => 'all'],
        ])['items'] ?? [];
    }

    /** @return array<string, array{release_id: string, workflow_status: string}> */
    public function soundfreshDuplicates(array $items, ?array $sessionState = null): array
    {
        return (array) ($this->post('/v1/soundfresh/pending', [
            'action' => 'search_all_release_duplicates',
            'session_state' => $sessionState,
            'options' => ['release_status' => 'all', 'duplicate_lookups' => $items],
        ])['matches'] ?? []);
    }

    public function moveSoundfreshToUploading(string $releaseUrl, ?array $sessionState = null): array
    {
        return $this->post('/v1/soundfresh/releases/upload-release', [
            'release_url' => $releaseUrl,
            'session_state' => $sessionState,
        ]);
    }

    public function extractLyrics(string $url, ?array $sessionState = null): array
    {
        return (array) ($this->post('/v1/soundfresh/releases/lyrics', ['release_url' => $url, 'session_state' => $sessionState])['tracks'] ?? []);
    }

    public function extract(string $jobId, string $url, ?array $sessionState = null): array
    {
        return $this->post('/v1/soundfresh/releases/extract', ['job_id' => $jobId, 'release_url' => $url, 'session_state' => $sessionState]);
    }

    public function prepareAttempt(string $jobId): array
    {
        return $this->post('/v1/jobs/'.rawurlencode($jobId).'/prepare', []);
    }

    public function createDraft(string $jobId, array $metadata, ?array $sessionState = null, bool $duplicatesChecked = false): array
    {
        return $this->post('/v1/soundon/drafts/create', ['job_id' => $jobId, 'target_action' => 'save_draft', 'metadata' => $metadata, 'session_state' => $sessionState, 'duplicates_checked' => $duplicatesChecked]);
    }

    public function findDraft(string $title, string $artist, ?array $sessionState = null): ?array
    {
        $result = $this->post('/v1/soundon/drafts/find', [
            'title' => $title,
            'artist' => $artist,
            'session_state' => $sessionState,
        ]);

        return ($result['found'] ?? false) ? $result : null;
    }

    /** @return array<string, array{found: bool, draft_id: string, draft_url: string}> */
    public function findDrafts(array $items, ?array $sessionState = null): array
    {
        return (array) ($this->post('/v1/soundon/drafts/find-many', [
            'items' => $items,
            'session_state' => $sessionState,
        ])['matches'] ?? []);
    }

    /** @return array<string, array{found: bool, status: string, release_url: string, upc: ?string, isrcs: array<int, string>, reason: ?string}> */
    public function releaseStatuses(array $items, ?array $sessionState = null): array
    {
        return (array) ($this->post('/v1/soundon/releases/statuses', [
            'items' => $items,
            'session_state' => $sessionState,
        ])['matches'] ?? []);
    }

    /** Exact title + artist lookup used only by the pre-upload duplicate gate. */
    public function releaseDuplicates(array $items, ?array $sessionState = null): array
    {
        return (array) ($this->post('/v1/soundon/releases/statuses', [
            'items' => $items,
            'strict_artist' => true,
            'session_state' => $sessionState,
        ])['matches'] ?? []);
    }

    public function verifySoundfreshIdentifiers(string $releaseUrl, string $upc, array $isrcs, ?array $sessionState = null): array
    {
        return (array) ($this->post('/v1/soundfresh/releases/verify-identifiers', [
            'release_url' => $releaseUrl,
            'upc' => $upc,
            'isrcs' => array_values($isrcs),
            'session_state' => $sessionState,
        ]) ?? []);
    }

    public function rejectSoundfreshRelease(string $releaseUrl, string $reason, ?array $sessionState = null): array
    {
        return (array) ($this->post('/v1/soundfresh/releases/reject', [
            'release_url' => $releaseUrl,
            'reason' => $reason,
            'session_state' => $sessionState,
        ]) ?? []);
    }

    public function review(string $jobId, string $url, string $draftId, ?array $sessionState = null): array
    {
        return $this->post('/v1/soundfresh/releases/review', ['job_id' => $jobId, 'release_url' => $url, 'aggregator' => 'SoundOn', 'draft_id' => $draftId, 'session_state' => $sessionState]);
    }

    public function discoverSelectors(string $platform, array $sessionState, string $url): array
    {
        return $this->post('/v1/selectors/discover', ['platform' => $platform, 'session_state' => $sessionState, 'url' => $url]);
    }

    public function status(string $jobId): array
    {
        return $this->get('/v1/jobs/'.rawurlencode($jobId));
    }

    public function cancel(string $jobId): array
    {
        return $this->post('/v1/jobs/'.rawurlencode($jobId).'/cancel', []);
    }

    /**
     * Read-only probe of a page whose step failed: visible controls plus ranked replacement candidates.
     * The worker never clicks during this call.
     *
     * @param  list<string>  $expected
     */
    public function healSelector(string $platform, string $step, array $expected, string $url, ?array $sessionState = null): array
    {
        return $this->post('/v1/selectors/heal', [
            'platform' => $platform, 'step' => $step, 'expected' => $expected, 'url' => $url, 'session_state' => $sessionState,
        ]);
    }

    public function cancelAll(): array
    {
        return $this->post('/v1/jobs/cancel-all', []);
    }

    private function post(string $path, array $payload): array
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $signature = hash_hmac('sha256', $timestamp.'.'.$nonce.'.'.$json, $this->hmacKey());
        $response = $this->signed($timestamp, $nonce, $signature)->withBody($json, 'application/json')->post($path);
        $this->throwWorkerError($response);

        $data = (array) $response->json('data', []);
        // Persist cookies refreshed by successful platform operations. A
        // concurrent request must not overwrite a newer login/refresh. Use an
        // atomic compare-and-swap: SQLite has no row lock and upgrading a read
        // transaction to a write can fail immediately despite busy_timeout.
        $platform = str_starts_with($path, '/v1/soundfresh/') ? 'soundfresh'
            : (str_starts_with($path, '/v1/soundon/') ? 'soundon' : null);
        if ($platform && is_array($payload['session_state'] ?? null)
            && is_array($data['session_state'] ?? null)) {
            for ($attempt = 0; $attempt < 5; $attempt++) {
                try {
                    $account = AutomationAccount::query()->where('platform', $platform)->first();
                    if (! $account || $account->status !== 'active'
                        || $account->session_state_encrypted != $payload['session_state']) {
                        break;
                    }
                    $previous = $account->getRawOriginal('session_state_encrypted');
                    $account->session_state_encrypted = $data['session_state'];
                    AutomationAccount::query()->whereKey($account->getKey())
                        ->where('status', 'active')->where('session_state_encrypted', $previous)
                        ->update(['session_state_encrypted' => $account->getAttributes()['session_state_encrypted'],
                            'last_authenticated_at' => now()]);
                    break;
                } catch (QueryException $error) {
                    if (! preg_match('/database (?:is )?(?:locked|busy)|SQLITE_BUSY|SQLITE_LOCKED/i', $error->getPrevious()?->getMessage() ?? '')) {
                        throw $error;
                    }
                    if ($attempt === 4) {
                        // The remote operation already succeeded. Do not mark
                        // it failed/re-upload because an optional cookie write
                        // was busy. Never log SQL containing session secrets.
                        Log::warning('Platform operation succeeded; session refresh deferred because the database is busy.', ['platform' => $platform]);
                        break;
                    }
                    usleep(100000 * ($attempt + 1));
                }
            }
            unset($data['session_state']);
        }

        return $data;
    }

    private function get(string $path): array
    {
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $signature = hash_hmac('sha256', $timestamp.'.'.$nonce.'.', $this->hmacKey());
        $response = $this->signed($timestamp, $nonce, $signature)->get($path);
        $this->throwWorkerError($response);

        return (array) $response->json('data', []);
    }

    private function hmacKey(): string
    {
        $key = (string) config('automation.hmac_key');
        if ($key === '') {
            throw new RuntimeException('AUTOMATION_HMAC_KEY is not configured.');
        }

        return $key;
    }

    private function throwWorkerError(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        // Laravel's default RequestException message truncates response bodies.
        // Preserve the worker's structured error so the classifier and admin UI
        // can identify the exact SoundOn control that failed.
        $workerError = $response->json('error');
        $workerMessage = $response->json('message');
        if (is_string($workerError) && $workerError !== '') {
            // Fastify's default 500 response uses the unhelpful error label
            // "Internal Server Error" while placing the Playwright/route cause
            // in `message`. Prefer that cause so failed automation runs can be
            // diagnosed from the release row without the worker log.
            if (
                is_string($workerMessage)
                && $workerMessage !== ''
                && in_array(strtolower($workerError), ['internal server error', 'error'], true)
            ) {
                $workerError = $workerMessage;
            }

            $step = $response->json('step');
            if (is_string($step) && $step !== '') {
                $recent = $response->json('recent_steps');
                $screenshot = $response->json('screenshot');

                throw new WorkerStepFailure(
                    $workerError,
                    $response->status(),
                    $step,
                    is_array($recent) ? array_values(array_filter($recent, 'is_string')) : [],
                    is_string($screenshot) ? $screenshot : null,
                );
            }

            throw new RuntimeException($workerError, $response->status());
        }

        $response->throw();
    }

    private function signed(string $timestamp, string $nonce, string $signature): PendingRequest
    {
        return $this->request()->withHeaders([
            'X-Automation-Timestamp' => $timestamp,
            'X-Automation-Nonce' => $nonce,
            'X-Automation-Signature' => $signature,
        ]);
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl((string) config('automation.worker_url'))
            ->acceptJson()
            ->connectTimeout(10)
            // EP/album forms process each track sequentially. Keep the HTTP
            // connection longer than the worker's adaptive album watchdog.
            ->timeout(2700);
    }
}
