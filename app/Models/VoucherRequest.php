<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One claim on one DR. Soft delete only (docs/vouchify-phase1.md). Money is a decimal string, never a float.
 */
#[Fillable([
    'ticket_no', 'customer_id', 'dr_no', 'customer_dr', 'shopify_order_name', 'dr_date', 'issue_type_id', 'pcs_claimed',
    'source', 'stage', 'account_specialist_id', 'notes',
])]
class VoucherRequest extends Model
{
    use SoftDeletes;

    /** Stage to what staff see (docs/design.md, Components). */
    public const STAGE_LABELS = [
        'filed' => 'To verify', 'returned' => 'Returned', 'endorsed' => 'Logistics', 'approved' => 'Approved',
        'issued' => 'Ready', 'used' => 'Used', 'rejected' => 'Closed', 'covered' => 'Closed',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'dr_date' => 'date:Y-m-d',
            'bos_received_date' => 'date:Y-m-d',
            'amount_computed' => 'decimal:2',
            'amount_approved' => 'decimal:2',
            'auto_validated' => 'boolean',
        ];
    }

    /**
     * For a where(): what a person with only requests.view_own sees: the requests assigned to them, and RA requests nobody
     * owns yet (until customers are mapped to an account specialist, docs/rules.md, RA). $p is the table alias, like 'r.'.
     */
    public static function mine(int $userId, string $p = ''): \Closure
    {
        return fn ($q) => $q->where("{$p}account_specialist_id", $userId)
            ->orWhere(fn ($q) => $q->whereNull("{$p}account_specialist_id")->where("{$p}source", 'ra'));
    }

    /**
     * The ticket number: RTV-, the order's digits, then the DR's last digits without leading zeros.
     * CRS45500 + MADBDR0000037690 gives RTV-45500-37690. Null when either has no usable digits, or it will not
     * fit the column.
     */
    public static function ticketFor(string $orderReference, string $drNo): ?string
    {
        $order = ltrim(preg_replace('/\D/', '', $orderReference), '0');
        preg_match('/\d+$/', $drNo, $tail);
        $dr = ltrim($tail[0] ?? '', '0');

        $ticket = "RTV-{$order}-{$dr}";

        return $order === '' || $dr === '' || strlen($ticket) > 30 ? null : $ticket;
    }
}
