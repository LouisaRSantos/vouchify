<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * An egg product from the BOS item master, copied by `SyncItems`. Read only in Vouchify.
 */
#[Fillable(['code', 'name', 'type', 'unit', 'pcs_per_unit', 'synced_at'])]
class Item extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['synced_at' => 'datetime'];
    }
}
