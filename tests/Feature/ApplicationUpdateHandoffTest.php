<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Automation\ApplicationUpdate;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

final class ApplicationUpdateHandoffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccessControlSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin);
    }

    public function test_release_notes_are_plain_text_and_trimmed(): void
    {
        $body = "<b>Perbaikan</b> update\r\n- Satu\r\n".str_repeat('x', 1500);
        Http::fake(['api.github.com/*' => Http::response([
            'tag_name' => 'v1.1.999',
            'body' => $body,
            'assets' => [],
        ])]);
        Cache::forget('soundmatic-release:'.config('automation.update_repository'));

        Livewire::test(ApplicationUpdate::class)
            ->call('checkForUpdate')
            ->assertSet('releaseNotes', function (?string $notes): bool {
                return $notes !== null
                    && str_starts_with($notes, "Perbaikan update\n- Satu\n")
                    && ! str_contains($notes, '<b>')
                    && mb_strlen($notes) <= 1201;
            });
    }

    public function test_failed_desktop_handoff_re_enables_the_update_button_with_a_clear_message(): void
    {
        Livewire::test(ApplicationUpdate::class)
            ->call('updateHandoffFailed')
            ->assertSet('installStarted', false)
            ->assertSet('message', fn (?string $message): bool => str_contains((string) $message, 'aplikasi desktop SoundMatic'));
    }
}
