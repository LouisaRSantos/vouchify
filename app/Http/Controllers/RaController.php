<?php

namespace App\Http\Controllers;

use App\Models\IssueType;
use App\Models\VoucherRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The staff RA records page (slice 28, docs/rules.md, RA). Read only. A record is a request with `source = ra`, so there is no
 * table of its own: the returns the RA app sent that made no request (a DR already filed) are not stored and not listed
 * (the user's decision, 2026-12-22). Who sees which one is the Requests list's rule (`VoucherRequest::mine`).
 */
class RaController extends Controller
{
    private const PER_PAGE = 10;

    /**
     * GET /api/ras (ras.view): one page of 10, 3 queries (auth, the count, the page). ?q= searches customer name, RA number, DR and the
     * request number; ?sort= name|pcs|t|amount with ?dir=; ?page=. Newest first unless sorted.
     */
    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        // `!` is the escape character: SQLite's LIKE has no default one, so say so for both databases
        $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $own = ! $request->user()->hasPermission('requests.every');

        $base = fn () => DB::table('voucher_requests as r')
            ->leftJoin('customers as c', 'c.id', '=', 'r.customer_id') // left: the requests are read first (RequestController::index)
            ->whereNotNull('r.ra_no') // every RA request, also one its customer changed (it is their claim by then)
            ->whereNull('r.deleted_at')
            ->when($own, fn ($b) => $b->where(VoucherRequest::mine($request->user()->id, 'r.')))
            ->when($q !== '', fn ($b) => $b->whereRaw(
                "(c.name like ? escape '!' or r.ra_no like ? escape '!' or r.dr_no like ? escape '!' or r.ticket_no like ? escape '!')",
                array_fill(0, 4, $like),
            ));

        // 1: how many match
        $total = $base()->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, (int) $request->query('page', 1)), $pages);

        $sort = match ($request->query('sort')) {
            'name' => 'c.name',
            'pcs' => 'r.pcs_claimed',
            't' => 'r.created_at',
            'amount' => 'coalesce(r.amount_computed, 0)',
            default => null,
        };

        // 2: the page
        $rows = $base()
            ->when($sort !== null, fn ($b) => $b->orderByRaw($sort.' '.($request->query('dir') === 'desc' ? 'desc' : 'asc')))
            ->orderByDesc('r.id')
            ->forPage($page, self::PER_PAGE)
            ->get(['r.id', 'r.ticket_no', 'r.ra_no', 'r.dr_no', 'r.issue_type_id', 'r.pcs_claimed', 'r.amount_computed', 'r.created_at', 'c.name as customer']);

        $types = array_column(IssueType::cached(), 'name', 'id');

        return response()->json([
            'items' => $rows->map(fn ($r) => [
                'id' => $r->id,
                'ticket' => $r->ticket_no,
                'ra' => $r->ra_no,
                'customer' => $r->customer,
                'dr' => $r->dr_no,
                'issue' => $types[$r->issue_type_id] ?? '',
                'pcs' => $r->pcs_claimed,
                'amount' => $r->amount_computed === null ? null : bcadd((string) $r->amount_computed, '0', 2), // the BOS amount: DECIMAL as a string
                'received_at' => $r->created_at ? Carbon::parse($r->created_at)->toIso8601String() : null,
            ])->values(),
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ]);
    }
}
