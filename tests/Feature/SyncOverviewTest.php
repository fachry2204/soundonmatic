<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Automation\SyncOverview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

final class SyncOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_syncron_page_renders_its_heading_and_menu_entry(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(SyncOverview::class)->assertSee('Syncron');
        $this->get(route('automation.syncron'))->assertDontSee('Halaman tidak ditemukan');
        $this->assertStringContainsString('data-syncron-url=', view('components.automation-nav')->render());
    }
}
