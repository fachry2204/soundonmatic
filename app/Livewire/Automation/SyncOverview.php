<?php

declare(strict_types=1);

namespace App\Livewire\Automation;

use Illuminate\Contracts\View\View;
use Livewire\Component;

/** Menu entry for synchronization. Its contents are added in a later change. */
final class SyncOverview extends Component
{
    public function render(): View
    {
        return view('livewire.automation.sync-overview');
    }
}
