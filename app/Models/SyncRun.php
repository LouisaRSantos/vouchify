<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One run of a background job: when, how it ended, and what it did.
 */
#[Fillable(['type', 'status', 'started_at', 'finished_at', 'counts', 'error'])]
class SyncRun extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime', 'counts' => 'array'];
    }
}
