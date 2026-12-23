<?php

namespace App\Http\Controllers;

use App\Models\IssueType;
use App\Support\Preview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A customer's Home, the egg wallet (slice 32b, `auth:customer`; docs/rules.md, Roles). GET /api/my/home: 3 queries (auth, the voucher
 * totals in one aggregate, the open requests and the latest used vouchers as one UNION ALL). Same scope as the Requests and Vouchers
 * pages: their own, not deleted, no imported request in "in progress", `active` and `used` vouchers (old-sheet ones included).
 * Each part is sent only if the Customer role holds its permission (`requests.view`, `vouchers.view`), so a switch on the Roles screen
 * also hides it here; a part left out costs no query. Nothing from BOS or staff leaves here (the rows are those of the Requests list).
 */
class MyHomeController extends Controller
{
    /** The newest open requests shown (returned ones first), and the latest used vouchers. */
    private const PROGRESS = 10;

    private const USED = 5;

    /** A request is "in progress" until its voucher is made: after that it lives in the wallet. */
    private const OPEN = ['filed', 'returned', 'endorsed', 'approved'];

    public function __invoke(Request $request): JsonResponse
    {
        $me = $request->user();
        $canRequests = $me->hasPermission('requests.view');
        $canVouchers = $me->hasPermission('vouchers.view');
        // the tester's customer preview: the wallet, used vouchers and requests in progress are another customer's (read only)
        $whose = Preview::of($me)['id'] ?? $me->id;

        $wallet = null;
        if ($canVouchers) {
            $s = DB::table('vouchers as v')
                ->join('voucher_requests as r', 'r.id', '=', 'v.request_id')
                ->where('v.customer_id', $whose)->whereIn('v.status', ['active', 'used'])->whereNull('r.deleted_at')
                ->selectRaw("coalesce(sum(case when v.status = 'active' then 1 else 0 end), 0) as ready_n,
                    coalesce(sum(case when v.status = 'active' then v.amount else 0 end), 0) as ready_amt,
                    coalesce(sum(case when v.status = 'used' then 1 else 0 end), 0) as used_n,
                    coalesce(sum(case when v.status = 'used' then v.amount else 0 end), 0) as used_amt")
                ->first();
            $wallet = [
                'ready' => ['n' => (int) $s->ready_n, 'amt' => MyVoucherController::money($s->ready_amt)],
                'used' => ['n' => (int) $s->used_n, 'amt' => MyVoucherController::money($s->used_amt)],
            ];
        }

        // one query: the open requests ('p') and the latest used vouchers ('u') in the same columns, in the same order (a union is positional)
        $cols = ['kind', 'id', 'ticket_no', 'issue_type_id', 'pcs_claimed', 'stage', 'remarks', 'amount_approved', 'created_at', 'specialist', 'code', 'amount', 'used_at', 'used_order_name'];
        $select = fn (array $expr) => implode(', ', array_map(fn ($c) => ($expr[$c] ?? 'null')." as {$c}", $cols));
        $parts = [];
        if ($canRequests) {
            $parts[] = DB::table('voucher_requests as r')
                ->leftJoin('users as s', 's.id', '=', 'r.account_specialist_id')
                ->where('r.customer_id', $whose)->whereNull('r.deleted_at')->where('r.source', '<>', 'import')->whereIn('r.stage', self::OPEN)
                ->orderByRaw("case when r.stage = 'returned' then 0 else 1 end")->orderByDesc('r.id')->limit(self::PROGRESS)
                ->selectRaw($select([
                    'kind' => "'p'", 'id' => 'r.id', 'ticket_no' => 'r.ticket_no', 'issue_type_id' => 'r.issue_type_id', 'pcs_claimed' => 'r.pcs_claimed', 'stage' => 'r.stage',
                    'remarks' => 'r.remarks', 'amount_approved' => 'r.amount_approved', 'created_at' => 'r.created_at', 'specialist' => 's.name',
                ]));
        }
        // nothing used: the totals already say so, so no read for the list
        if ($canVouchers && $wallet['used']['n'] > 0) {
            $parts[] = DB::table('vouchers as v')
                ->join('voucher_requests as r', 'r.id', '=', 'v.request_id')
                ->where('v.customer_id', $whose)->where('v.status', 'used')->whereNull('r.deleted_at')
                ->orderByDesc('v.used_at')->orderByDesc('v.id')->limit(self::USED)
                ->selectRaw($select(['kind' => "'u'", 'id' => 'v.id', 'code' => 'v.code', 'amount' => 'v.amount', 'used_at' => 'v.used_at', 'used_order_name' => 'v.used_order_name']));
        }

        $rows = collect();
        if ($parts) {
            $first = array_shift($parts);
            foreach ($parts as $p) {
                $first->unionAll($p);
            }
            $rows = $first->get();
        }

        $types = array_column(IssueType::cached(), 'name', 'id');

        return response()->json([
            'can' => ['requests' => $canRequests, 'vouchers' => $canVouchers],
            'wallet' => $wallet,
            'progress' => $rows->where('kind', 'p')->map(fn ($r) => MyRequestController::row($r, $types))->values(),
            'used' => $rows->where('kind', 'u')->map(fn ($r) => [
                'id' => $r->id,
                'code' => $r->code,
                'amount' => MyVoucherController::money($r->amount),
                'used_at' => $r->used_at ? Carbon::parse($r->used_at)->toIso8601String() : null,
                'order' => $r->used_order_name,
            ])->values(),
        ]);
    }
}
