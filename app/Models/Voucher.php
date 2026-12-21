<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The Shopify code made for one approved request. pending until Shopify confirms, then active, used (usage sync),
 * or failed (the error is kept for the retry). Money is a decimal string, never a float.
 */
#[Fillable(['request_id', 'customer_id', 'dr_no', 'code', 'amount', 'shopify_discount_id', 'status', 'attempts', 'error', 'issued_at'])]
class Voucher extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'issued_at' => 'datetime', 'emailed_at' => 'datetime', 'used_at' => 'datetime', 'checked_at' => 'datetime'];
    }
}
