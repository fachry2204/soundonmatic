<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UiChangeProposal extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['candidates' => 'array', 'visible_controls' => 'array', 'decided_at' => 'datetime'];
    }
}
