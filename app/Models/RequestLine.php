<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One BOS line with returns behind a claim's amount. Money is a decimal string, never a float.
 */
#[Fillable(['request_id', 'item_code', 'item_desc', 'pcs', 'price_per_pc', 'amount'])]
class RequestLine extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['price_per_pc' => 'decimal:4', 'amount' => 'decimal:2'];
    }
}
