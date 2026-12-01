<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Automation\ApplicationUpdate;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_failed_desktop_handoff_re_enables_the_update_button_with_a_clear_message(): void
    {
        Livewire::test(ApplicationUpdate::class)
            ->call('updateHandoffFailed')
            ->assertSet('installStarted', false)
            ->assertSet('message', fn (?string $message): bool => str_contains((string) $message, 'aplikasi desktop SoundMatic'));
    }
}
