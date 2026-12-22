<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * One row per mother branch, keyed by email. The Shopify customer ID is text and stays empty until the Shopify
 * customer sync matches the email (docs/rules.md, Customers). Signs in on the `customer` guard (slice 30a) only once that ID is set.
 */
#[Fillable(['email', 'name', 'phone'])]
#[Hidden(['password', 'remember_token', 'reset_code_hash'])]
class Customer extends Authenticatable
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['password' => 'hashed', 'is_active' => 'boolean', 'last_login_at' => 'datetime', 'synced_at' => 'datetime'];
    }
}
