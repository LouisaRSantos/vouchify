<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** One BOS customer code (`dr_cust_no`) under a customer. Unconfirmed until an admin checks it (slice 15c). */
#[Fillable(['customer_id', 'bos_cust_no', 'branch_name', 'is_mother', 'source', 'confirmed_at'])]
class CustomerBosCode extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_mother' => 'boolean', 'confirmed_at' => 'datetime'];
    }
}
