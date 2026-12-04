<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Enums\Platform;
use App\Models\UiChangeProposal;
use Throwable;

/**
 * Records a platform UI change once, with read-only evidence and selector candidates.
 * It never clicks, fills or submits anything; approved candidates are applied later by review.
 */
final class UiChangeReporter
{
    public function __construct(
        private readonly AttentionNotifier $notifier,
        private readonly PlaywrightClient $worker,
        private readonly SessionManager $sessions,
    ) {}

    /** @return array{platform: string, step: string, url: ?string}|null */
    public static function parse(string $message): ?array
    {
        if (! preg_match('/\b(SOUNDFRESH|SOUNDON)_UI_CHANGED:([a-z0-9_]+)/i', $message, $match)) {
            return null;
        }
        $url = preg_match('/url=(https?:\/\/\S+)/i', $message, $urlMatch) ? rtrim($urlMatch[1], '.,;') : null;

        return [
            'platform' => strtolower($match[1]) === 'soundfresh' ? 'soundfresh' : 'soundon',
            'step' => strtolower($match[2]),
            'url' => $url,
        ];
    }

    /** upload_release_button → "upload release": the words a person would look for on the page. */
    public static function expectedLabel(string $step): array
    {
        $words = preg_replace('/_(button|dropdown|input|tab|submit)$/', '', $step) ?? $step;

        return array_values(array_filter(explode('_', $words)));
    }

    public function report(string $message, ?string $releaseJobId = null, bool $heal = true): ?UiChangeProposal
    {
        $parsed = self::parse($message);
        if ($parsed === null) {
            return null;
        }

        $existing = UiChangeProposal::query()
            ->where('platform', $parsed['platform'])->where('step', $parsed['step'])->where('status', 'pending')
            ->first();
        if ($existing !== null) {
            $existing->increment('occurrences');
            $existing->update(['message' => $message, 'page_url' => $parsed['url'] ?? $existing->page_url, 'release_job_id' => $releaseJobId ?? $existing->release_job_id]);

            return $existing;
        }

        $evidence = $heal ? $this->collectEvidence($parsed) : [];
        $proposal = UiChangeProposal::create([
            'platform' => $parsed['platform'],
            'step' => $parsed['step'],
            'message' => $message,
            'page_url' => $parsed['url'],
            'release_job_id' => $releaseJobId,
            'candidates' => $evidence['candidates'] ?? [],
            'visible_controls' => array_slice($evidence['controls'] ?? [], 0, 60),
        ]);

        $this->notifier->send(
            'ui_change_detected',
            'Tampilan '.$parsed['platform'].' berubah pada langkah '.$parsed['step'].'. Tinjau usulan selector: php artisan selectors:review list',
            null,
            $releaseJobId,
            'UI_CHANGED',
        );

        return $proposal;
    }

    /** @return array{candidates?: list<array{role: string, name: string, score: float}>, controls?: list<string>} */
    private function collectEvidence(array $parsed): array
    {
        if ($parsed['url'] === null) {
            return [];
        }
        try {
            $platform = $parsed['platform'] === 'soundfresh' ? Platform::Soundfresh : Platform::SoundOn;
            $state = $this->sessions->ensure($platform)->session_state_encrypted;

            return $this->worker->healSelector($parsed['platform'], $parsed['step'], self::expectedLabel($parsed['step']), $parsed['url'], $state);
        } catch (Throwable $error) {
            // Evidence is a bonus; the proposal and notification must still be recorded.
            report($error);

            return [];
        }
    }
}
