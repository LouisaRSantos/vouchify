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
    /** Permission check against the Customer role's cached list (slice 31a): 0 queries when warm. Code checks permissions, never role names. */
    public function hasPermission(string $code): bool
    {
        return ($id = Role::customerId()) !== null && in_array($code, Role::cached($id)['permissions'], true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['password' => 'hashed', 'is_active' => 'boolean', 'last_login_at' => 'datetime', 'synced_at' => 'datetime'];
    }
}
