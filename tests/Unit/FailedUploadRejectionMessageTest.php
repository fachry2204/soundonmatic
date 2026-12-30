<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\ReleaseJob;
use App\Services\Automation\FailedUploadRejection;
use PHPUnit\Framework\TestCase;

final class FailedUploadRejectionMessageTest extends TestCase
{
    private function job(string $reason): ReleaseJob
    {
        $job = new ReleaseJob();
        $job->release_title = 'WAKTU TLAH BERLALU';
        $job->soundon_rejection_reason = $reason;

        return $job;
    }

    public function test_artwork_text_mismatch_is_explained_in_indonesian_without_upc_or_isrc_advice(): void
    {
        $message = FailedUploadRejection::platformReason($this->job(
            'Artwork: text on artwork does not match the release information. (usually you can add album title, track title, artist name on artwork; any text which is not contained in your release information cannot be added on artwork.)'
        ));

        $this->assertStringContainsString('Teks pada sampul tidak sesuai', $message);
        $this->assertStringNotContainsString('does not', $message);
        $this->assertStringNotContainsString('UPC', $message);
        $this->assertStringNotContainsString('ISRC', $message);
    }

    public function test_upc_or_isrc_rejection_mentions_the_code_advice(): void
    {
        $upc = FailedUploadRejection::platformReason($this->job('UPC code already used by another release in our library.'));
        $this->assertStringContainsString('Kode UPC yang dicantumkan sudah digunakan', $upc);
        $this->assertStringContainsString('kode UPC atau ISRC', $upc);

        $isrc = FailedUploadRejection::platformReason($this->job('ISRC code is invalid for track 2.'));
        $this->assertStringContainsString('Kode ISRC', $isrc);
        $this->assertStringContainsString('kode UPC atau ISRC', $isrc);
    }

    public function test_unknown_english_reason_falls_back_to_indonesian(): void
    {
        $message = FailedUploadRejection::platformReason($this->job('Some unexpected English remark from the reviewer.'));

        $this->assertStringContainsString('Pengajuan rilisan belum disetujui', $message);
        $this->assertStringNotContainsString('reviewer', $message);
    }

    public function test_unauthorized_sample_rejection_is_translated_without_provider_name(): void
    {
        $message = FailedUploadRejection::platformReason($this->job(
            'Audio: Suspected unauthorized use of music samples or beats or an unauthorized remix. If you have permission, contact SoundOn.'
        ));

        $this->assertStringContainsString('sampel musik, beat, atau remix tanpa izin', $message);
        $this->assertStringNotContainsString('soundon', strtolower($message));
        $this->assertStringNotContainsString('Suspected', $message);
    }
}
