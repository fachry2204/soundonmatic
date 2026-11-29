<?php

namespace App\Services\Automation;

use App\Enums\AutomationRunStatus;
use App\Models\AutomationRun;
use Illuminate\Support\Collection;

final class CompletionSummary
{
    public static function forRun(?AutomationRun $run, Collection $jobs, bool $statusCheck = false): ?array
    {
        if (! $run || ! in_array($run->status, [AutomationRunStatus::Completed, AutomationRunStatus::CompletedNoPending], true)
            || data_get($run->summary_json, 'collection_pending', false)
            || (! $statusCheck && data_get($run->summary_json, 'duplicate_check_completed') === false)) {
            return null;
        }
        if ($jobs->contains(fn ($job) => in_array($job->soundfresh_verify_status, ['sending', 'rejecting'], true)
            || ($statusCheck
                ? ! in_array($job->soundon_check_status, ['detected', 'not_found', 'failed'], true)
                : ! in_array($job->status->value, ['completed', 'failed', 'needs_attention', 'skipped'], true)))) {
            return null;
        }
        $total = $jobs->count();
        $attention = $jobs->filter(fn ($job) => $job->soundfresh_verify_status === 'failed'
            || ($statusCheck ? in_array($job->soundon_check_status, ['not_found', 'failed'], true)
                : in_array($job->status->value, ['failed', 'needs_attention'], true)))->count();
        $title = $statusCheck ? 'Cek status rilis sudah selesai' : 'Proses Ambil Rilisan sudah selesai';
        $message = $total === 0
            ? ($statusCheck ? 'Tidak ada rilisan Uploading Soundfresh yang perlu diperiksa.' : 'Tidak ada rilisan Pending Soundfresh yang perlu diproses.')
            : "Seluruh {$total} rilisan telah selesai diproses. ";
        if ($total > 0) {
            $message .= $statusCheck
                ? $jobs->where('soundon_check_status', 'detected')->count().' terdeteksi, '.$jobs->where('soundon_check_status', 'not_found')->count().' tidak terdeteksi, '.$jobs->where('soundon_check_status', 'failed')->count().' gagal diperiksa.'
                : $jobs->filter(fn ($job) => $job->status === \App\Enums\ReleaseJobStatus::Completed && $job->soundfresh_verify_status !== 'failed')->count().' selesai, '.$attention.' perlu perhatian, '.$jobs->where('status', \App\Enums\ReleaseJobStatus::Skipped)->count().' dilewati.';
        }
        if ($statusCheck && ($failedUpdates = $jobs->where('soundfresh_verify_status', 'failed')->count()) > 0) {
            $message .= " {$failedUpdates} pembaruan Soundfresh gagal.";
        }
        if ($attention > 0) $message .= ' Proses selesai dengan catatan; periksa alasan pada tabel untuk rilisan yang masih bermasalah.';

        return compact('title', 'message', 'attention');
    }
}
