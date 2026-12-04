<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\UiChangeProposal;
use App\Services\Automation\UiChangeReporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class UiChangeReporterTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = 'SOUNDFRESH_UI_CHANGED:upload_release_button:buttons=["Upload"]:url=https://cms.soundfresh.id/v2/admin/releases/abc';

    public function test_parse_reads_platform_step_and_url(): void
    {
        $parsed = UiChangeReporter::parse(self::MESSAGE);

        $this->assertSame(['platform' => 'soundfresh', 'step' => 'upload_release_button', 'url' => 'https://cms.soundfresh.id/v2/admin/releases/abc'], $parsed);
        $this->assertSame('soundon', UiChangeReporter::parse('SOUNDON_UI_CHANGED:field:Title')['platform']);
        $this->assertNull(UiChangeReporter::parse('ASSET_MISSING:cover'));
    }

    public function test_expected_label_turns_a_step_into_search_words(): void
    {
        $this->assertSame(['upload', 'release'], UiChangeReporter::expectedLabel('upload_release_button'));
        $this->assertSame(['reject', 'reason'], UiChangeReporter::expectedLabel('reject_reason_input'));
    }

    public function test_repeated_failures_for_one_step_update_a_single_pending_proposal(): void
    {
        $reporter = app(UiChangeReporter::class);

        $first = $reporter->report(self::MESSAGE, null, false);
        $second = $reporter->report(self::MESSAGE, null, false);

        $this->assertSame(1, UiChangeProposal::query()->count());
        $this->assertSame($first->id, $second->id);
        $this->assertSame(2, $second->fresh()->occurrences);
    }

    public function test_approving_a_proposal_writes_the_candidate_override(): void
    {
        $proposal = UiChangeProposal::create([
            'platform' => 'soundfresh', 'step' => 'upload_release_button', 'message' => self::MESSAGE,
            'candidates' => [['role' => 'button', 'name' => 'Upload', 'score' => 0.5], ['role' => 'button', 'name' => 'Upload Release', 'score' => 1.0]],
        ]);
        $path = storage_path('app/selector-overrides.json');
        @unlink($path);

        try {
            $this->artisan('selectors:review', ['action' => 'approve', 'id' => $proposal->id])->assertSuccessful();

            $overrides = json_decode((string) file_get_contents($path), true);
            $this->assertSame('Upload Release', $overrides['upload_release_button']['name']);
            $this->assertSame('approved', $proposal->fresh()->status);
        } finally {
            @unlink($path);
        }
    }
}
