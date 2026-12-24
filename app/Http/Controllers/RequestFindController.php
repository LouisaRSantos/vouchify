<?php

namespace App\Http\Controllers;

use App\Models\VoucherRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/requests/find?q= : the phone's Find egg and the desktop page search (slice 29).
 * Up to 8 requests whose ticket, DR, order, RA number or customer name or email contain q; an empty q gives the newest.
 * The ones that need this person come first (VoucherRequest::needsYou), then newest. Scoped as the list is.
 * Queries: 2 (auth, the match with the "waiting" flag and the order in one select).
 */
class RequestFindController extends Controller
{
    private const LIMIT = 8;

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 60);
        // `!` is the escape character: SQLite's LIKE has no default one, so say so for both databases
        $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        [$needSql, $needArgs] = VoucherRequest::needsYou($user, 'r.') ?? ['0 = 1', []];

        $rows = DB::table('voucher_requests as r')
            ->leftJoin('customers as c', 'c.id', '=', 'r.customer_id') // left: the requests are read first (RequestController::index)
            ->whereNull('r.deleted_at')
            ->when(! $user->hasPermission('requests.every'), fn ($query) => $query->where(VoucherRequest::mine($user->id, 'r.')))
            ->when($q !== '', fn ($query) => $query->whereRaw(
                "(r.ticket_no like ? escape '!' or r.dr_no like ? escape '!' or r.shopify_order_name like ? escape '!' or r.ra_no like ? escape '!' or c.name like ? escape '!' or c.email like ? escape '!')",
                array_fill(0, 6, $like),
            ))
            ->selectRaw("r.id, r.ticket_no, r.dr_no, r.pcs_claimed, r.stage, c.name as customer, ({$needSql}) as waiting", $needArgs)
            ->orderByRaw("({$needSql}) desc", $needArgs)
            ->orderByDesc('r.id')
            ->limit(self::LIMIT)
            ->get();

        return response()->json(['items' => $rows->map(fn ($r) => [
            'id' => $r->id,
            'ticket' => $r->ticket_no,
            'customer' => $r->customer,
            'dr' => $r->dr_no,
            'pcs' => $r->pcs_claimed,
            'stage' => $r->stage,
            'status' => VoucherRequest::STAGE_LABELS[$r->stage],
            'waiting' => (bool) $r->waiting,
        ])->values()]);
    }
}
