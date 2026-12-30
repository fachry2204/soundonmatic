<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Enums\ReleaseJobStatus;
use App\Models\ReleaseJob;

final class FailedUploadRejection
{
    /** Each group is one topic; within a group the first (most specific) match wins. */
    private const REASON_RULES = [
        [
            '/upc.*(?:already|used|duplicate)/i' => 'Kode UPC yang dicantumkan sudah digunakan untuk rilisan lain sehingga pengajuan ini belum dapat diterima.',
            '/upc/i' => 'Kode UPC pada rilisan ini belum sesuai dengan data yang diperiksa.',
        ],
        ['/isrc/i' => 'Kode ISRC pada salah satu lagu belum sesuai atau tidak dapat diverifikasi.'],
        ['/unauthori[sz]ed.*(?:sample|beat|remix)|(?:sample|beat|remix).*(?:unauthori[sz]ed|permission|licen[sc]e)/i' => 'Audio diduga menggunakan sampel musik, beat, atau remix tanpa izin. Jika Anda memiliki izin atau lisensinya, kirimkan bukti tersebut kepada tim Soundfresh.'],
        ['/cover (?:song|version)|unlicen[sc]ed cover/i' => 'Lagu diduga merupakan cover atau versi ulang tanpa lisensi. Lampirkan lisensi atau izin dari pemegang hak cipta.'],
        ['/already (?:exists|been (?:released|distributed))|duplicate (?:content|release|audio)|previously (?:released|distributed)/i' => 'Konten yang sama terdeteksi sudah pernah dirilis atau didistribusikan.'],
        ['/copyright|infring|ownership|rights holder/i' => 'Hak cipta atau kepemilikan konten belum dapat dipastikan. Lampirkan bukti kepemilikan atau izin penggunaan.'],
        ['/AI[- ]generated|artificial intelligence/i' => 'Konten diduga dibuat menggunakan kecerdasan buatan (AI) dan belum memenuhi ketentuan distribusi.'],
        ['/audio.*(?:quality|noise|distort|clipping|silen)|(?:poor|low)[- ]quality audio|white noise/i' => 'Kualitas audio belum memenuhi ketentuan, misalnya terdapat noise, distorsi, atau bagian hening.'],
        ['/imperson|misleading artist|artist name.*(?:mislead|similar|famous)/i' => 'Nama artis dinilai menyerupai atau berpotensi menyesatkan terhadap artis lain.'],
        ['/explicit/i' => 'Penanda lirik eksplisit (explicit) belum sesuai dengan isi lagu.'],
        [
            '/(?:artwork|cover art).*(?:blur|buram|low resolution|pixelat)/i' => 'Gambar sampul dinilai kurang jelas atau buram sehingga belum memenuhi pemeriksaan rilisan.',
            '/(?:artwork|cover art).*(?:text|teks|match|sesuai)/i' => 'Teks pada sampul tidak sesuai dengan informasi rilisan. Setiap teks di sampul, seperti judul album, judul lagu, atau nama artis, harus sama dengan data rilisan.',
            '/(?:artwork|cover art).*(?:logo|social|url|website|watermark)/i' => 'Gambar sampul memuat logo, media sosial, alamat situs, atau tanda air yang tidak diperbolehkan.',
            '/artwork|cover art/i' => 'Gambar sampul belum memenuhi ketentuan pemeriksaan rilisan.',
        ],
    ];

    public static function eligible(ReleaseJob $job, bool $processing = false): bool
    {
        return in_array($job->status, [ReleaseJobStatus::Failed, ReleaseJobStatus::NeedsAttention], true)
            && filled($job->error_code) && filled($job->soundfresh_release_url)
            && in_array($job->soundfresh_workflow_status, [null, '', 'pending', 'under_review', 'revision'], true)
            && ($processing ? $job->soundfresh_verify_status === 'rejecting'
                : ! in_array($job->soundfresh_verify_status, ['sending', 'rejecting', 'rejected', 'success'], true));
    }

    public static function reason(ReleaseJob $job): string
    {
        $error = ReadableReleaseError::explain($job->error_code, $job->error_message);
        [$reason, $action] = match ($job->error_code) {
            'ISRC_INVALID' => ['Kode ISRC pada salah satu atau beberapa lagu belum valid. ISRC harus terdiri dari 12 karakter dan digunakan untuk mengidentifikasi rekaman lagu.',
                'Mohon periksa kode ISRC pada setiap lagu, pastikan penulisannya benar dan sesuai rekaman yang didaftarkan. Jika ISRC belum tersedia, sampaikan kepada tim Soundfresh agar pengisian kode dapat diperiksa sebelum rilisan dikirim ulang.'],
            'UPC_INVALID' => ['Kode UPC rilisan belum valid sehingga identitas rilisan belum dapat diverifikasi.',
                'Mohon periksa kembali kode UPC dan pastikan kode tersebut sesuai dengan rilisan ini. Jika kode belum tersedia atau terdapat keraguan mengenai penggunaannya, hubungi tim Soundfresh untuk pemeriksaan lebih lanjut.'],
            'AUDIO_INVALID' => ['File audio belum lolos pemeriksaan yang diperlukan untuk melanjutkan pengiriman rilisan.',
                'Mohon periksa apakah file audio dapat diputar sampai selesai, sesuai dengan lagu yang didaftarkan, dan memenuhi persyaratan format yang ditampilkan di Soundfresh. Unggah kembali file yang sesuai apabila ditemukan masalah.'],
            'COVER_INVALID' => ['Gambar sampul belum lolos pemeriksaan yang diperlukan untuk melanjutkan pengiriman rilisan.',
                'Mohon periksa ukuran, format, keterbacaan gambar, serta kesesuaian sampul dengan judul dan artis yang didaftarkan. Perbaiki atau unggah ulang sampul sesuai persyaratan yang ditampilkan di Soundfresh.'],
            'SOUNDON_CONTRIBUTOR_NOT_PERSISTED', 'SOUNDON_ENTITY_MATCH_REQUIRED', 'SOUNDON_REQUIRED_FIELD_UNRESOLVED', 'SOUNDON_FORM_VALIDATION' => [
                'Data artis, penulis lagu, kontributor, atau isian wajib pada rilisan belum dapat dikonfirmasi tersimpan dengan benar.',
                'Mohon periksa kelengkapan nama dan peran setiap pihak serta kecocokannya dengan data di Soundfresh. Tim Soundfresh perlu memeriksa isian yang belum tersimpan sebelum pengiriman dilanjutkan. Jangan mengganti nama atau identitas artis tanpa dasar yang benar.'],
            default => [$error['title'].'. Penyelesaian proses belum dapat dikonfirmasi dan masih memerlukan pemeriksaan operator.',
                'Tim Soundfresh perlu memeriksa kendala pada halaman pengiriman dan memastikan apakah draft sudah tersimpan sebelum mencoba kembali. Kendala ini tidak dengan sendirinya menunjukkan bahwa file audio, sampul, atau data yang Anda kirimkan salah. Anda tidak perlu mengunggah ulang berkas kecuali tim meminta perbaikan tertentu.'],
        };

        return self::clientMessage($job, $reason, $action);
    }

    /**
     * Turns the reviewer's reason into Indonesian. English reviewer text is never
     * copied through; only the matched Indonesian sentence is used.
     */
    public static function platformReason(ReleaseJob $job): string
    {
        $source = trim((string) $job->soundon_rejection_reason);
        $codeIssue = preg_match('/\b(?:upc|isrc)\b/i', $source) === 1;
        // One reviewer note can name several problems; every matched one is reported.
        $reasons = array_values(array_filter(array_map(
            fn (array $rule): ?string => collect($rule)->first(fn (string $text, string $pattern): bool => preg_match($pattern, $source) === 1),
            self::REASON_RULES,
        )));
        if ($reasons === [] && preg_match('/audio/i', $source) === 1) {
            $reasons = ['File audio belum memenuhi ketentuan pemeriksaan rilisan.'];
        }
        $reason = $reasons !== [] ? implode(' ', $reasons)
            : 'Pengajuan rilisan belum disetujui. Alasan terperinci perlu diperiksa oleh tim Soundfresh sebelum menentukan perbaikan yang diperlukan.';
        $action = 'Mohon periksa kembali bagian yang disebutkan pada alasan di atas. Jika terdapat data atau berkas yang perlu diperbaiki, sesuaikan pada rilisan yang sama di Soundfresh.'
            .($codeIssue ? ' Untuk kendala kode UPC atau ISRC, konfirmasikan penggunaannya kepada tim Soundfresh sebelum mengganti kode.' : '')
            .' Jika alasan belum jelas, hubungi tim Soundfresh agar pemeriksaan lebih lanjut dapat dilakukan.';

        return self::clientMessage($job, $reason, $action);
    }

    private static function clientMessage(ReleaseJob $job, string $reason, string $action): string
    {
        $title = trim((string) $job->release_title);
        $intro = $title !== '' ? 'Rilisan “'.$title.'” belum dapat dilanjutkan ke tahap distribusi.' : 'Rilisan ini belum dapat dilanjutkan ke tahap distribusi.';
        $message = $intro."\n\nAlasan pemeriksaan: ".$reason."\n\nLangkah yang perlu dilakukan: ".$action
            ."\n\nSetelah kendala diselesaikan dan data diperiksa kembali, rilisan dapat diajukan ulang untuk peninjauan. Pesan ini tidak menyatakan bahwa rilisan sudah berhasil diterbitkan.";
        // Client messages must not expose a provider name, URL, or raw automation log.
        $message = preg_replace('/https?:\/\/\S+/i', '[tautan layanan distribusi]', $message);
        $message = preg_replace('/soundon/i', 'layanan distribusi', $message);
        return mb_substr($message, 0, 3000);
    }

    public static function fingerprint(ReleaseJob $job): string
    {
        return hash('sha256', json_encode([$job->status->value, $job->error_code, $job->error_message,
            $job->soundfresh_workflow_status, $job->soundfresh_release_url], JSON_THROW_ON_ERROR));
    }
}
