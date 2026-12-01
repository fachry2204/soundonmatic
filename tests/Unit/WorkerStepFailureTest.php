<?php

namespace Tests\Unit;

use App\Exceptions\WorkerStepFailure;
use PHPUnit\Framework\TestCase;

class WorkerStepFailureTest extends TestCase
{
    public function test_location_summary_names_the_last_step_and_screenshot_file(): void
    {
        $failure = new WorkerStepFailure(
            'SOUNDON_UI_CHANGED:field:Release date',
            501,
            'field:Release date',
            ['field:Title', 'field:Release date'],
            '/var/app/storage/screenshots/soundon-draft-error-123.png',
        );

        $this->assertSame(
            'Langkah terakhir di SoundOn: field:Release date. Screenshot worker: soundon-draft-error-123.png.',
            $failure->locationSummary(),
        );
    }

    public function test_location_summary_is_absent_without_a_step(): void
    {
        $this->assertNull((new WorkerStepFailure('AUTOMATION_FAILED', 501))->locationSummary());
    }
}
