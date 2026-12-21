<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per mother branch, keyed by email. The Shopify customer ID is text and stays empty until the Shopify
 * customer sync matches the email (docs/rules.md, Customers).
 */
#[Fillable(['email', 'name', 'phone'])]
class Customer extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'last_login_at' => 'datetime', 'synced_at' => 'datetime'];
    }
}
