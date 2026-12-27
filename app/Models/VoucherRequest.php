<?php

namespace App\Models;

use App\Support\SettingRules;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One claim on one DR. Soft delete only (docs/vouchify-phase1.md). Money is a decimal string, never a float.
 */
#[Fillable([
    'ticket_no', 'customer_id', 'dr_no', 'customer_dr', 'dr_key', 'shopify_order_name', 'dr_date', 'issue_type_id', 'pcs_claimed',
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
     * "Needs you" (slice 25), the one rule behind the Staff Home, the Requests list's `?stage=me` and the phone badge: a filed
     * request waits for someone who can endorse; an endorsed one waits for Logistics (User::approvesClaims) other than its endorser.
     * (The Dashboard's `need` is the same rule, worked out over its grouped rows.) A SQL condition and its bindings, with $p
     * the table alias like 'r.'; null when this person can do neither, so nothing ever needs them. A request from the old sheet
     * needs nobody while it is view only (QA-09, SettingRules::sheetOpen).
     *
     * @return array{0: string, 1: list<int>}|null
     */
    public static function needsYou(User $user, string $p = ''): ?array
    {
        $parts = [];
        $bind = [];
        if ($user->hasPermission('requests.endorse')) {
            $parts[] = "{$p}stage = 'filed'";
        }
        if ($user->approvesClaims()) {
            $parts[] = "({$p}stage = 'endorsed' and ({$p}endorsed_by is null or {$p}endorsed_by <> ?))";
            $bind[] = $user->id;
        }

        $mine = SettingRules::sheetOpen() ? '' : "{$p}source <> 'import' and ";

        return $parts ? ["({$mine}(".implode(' or ', $parts).'))', $bind] : null;
    }

    /**
     * The requests this person can see that need them, oldest first; null when nothing can. Alias `r`, not deleted.
     * Without requests.every only their own (self::mine).
     */
    public static function needingQuery(User $user): ?Builder
    {
        $need = self::needsYou($user, 'r.');

        return $need === null ? null : DB::table('voucher_requests as r')
            ->whereNull('r.deleted_at')
            ->when(! $user->hasPermission('requests.every'), fn ($q) => $q->where(self::mine($user->id, 'r.')))
            ->whereRaw($need[0], $need[1]);
    }

    /**
     * The ticket number: RTV-,the order's digits, then the DR's last digits without leading zeros.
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
