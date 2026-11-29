<?php

namespace Tests\Feature;

use App\Livewire\Automation\Dashboard;
use App\Livewire\Automation\ReleaseStatus;
use App\Models\AutomationRun;
use App\Models\ReleaseJob;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CompletionNoticeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccessControlSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('Admin');
        $this->actingAs($user);
    }

    private function job(AutomationRun $run, array $attributes = []): ReleaseJob
    {
        return ReleaseJob::create([...[
            'automation_run_id' => $run->id, 'soundfresh_release_id' => 'completion-test',
            'idempotency_key' => 'completion-test', 'release_title' => 'Contoh Rilisan',
            'soundfresh_release_url' => 'https://cms.soundfresh.id/releases/test',
            'status' => 'queued', 'soundfresh_workflow_status' => 'uploading',
        ], ...$attributes]);
    }

    public function test_upload_notice_waits_for_every_release_and_survives_polling(): void
    {
        $run = AutomationRun::create(['status' => 'completed', 'pending_found' => 1]);
        $job = $this->job($run);
        $page = Livewire::test(Dashboard::class)->assertDontSee('Proses Ambil Rilisan sudah selesai');
        $job->update(['status' => 'needs_attention']);
        $page->call('refreshMonitor')->assertSee('Proses Ambil Rilisan sudah selesai')
            ->assertSee('1 perlu perhatian')->assertSee('Proses selesai dengan catatan');
        $page->call('refreshMonitor')->assertSee('Proses Ambil Rilisan sudah selesai');
        $run->update(['status' => 'queued', 'summary_json' => ['collection_pending' => true]]);
        $page->call('refreshMonitor')->assertDontSee('Proses Ambil Rilisan sudah selesai');
    }

    public function test_status_notice_waits_for_soundfresh_verification_and_ignores_table_filters(): void
    {
        $run = AutomationRun::create(['status' => 'completed', 'summary_json' => ['purpose' => 'soundon_status_check']]);
        $job = $this->job($run, ['status' => 'completed', 'soundon_check_status' => 'detected', 'soundfresh_verify_status' => 'sending']);
        $page = Livewire::test(ReleaseStatus::class)->assertDontSee('Cek status rilis sudah selesai');
        $job->update(['soundfresh_verify_status' => 'success']);
        $page->set('search', 'no matching rows')->assertSee('Cek status rilis sudah selesai')->assertSee('1 terdeteksi');
        $run->update(['status' => 'running']);
        $page->call('$refresh')->assertDontSee('Cek status rilis sudah selesai');
    }

    public function test_empty_completed_runs_explain_that_there_is_nothing_to_process(): void
    {
        AutomationRun::create(['status' => 'completed_no_pending']);
        Livewire::test(Dashboard::class)->assertSee('Tidak ada rilisan Pending Soundfresh yang perlu diproses.');
        AutomationRun::create(['status' => 'completed', 'summary_json' => ['purpose' => 'soundon_status_check']]);
        Livewire::test(ReleaseStatus::class)->assertSee('Tidak ada rilisan Uploading Soundfresh yang perlu diperiksa.');
    }
}
