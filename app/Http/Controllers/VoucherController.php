<?php

namespace App\Http\Controllers;

use App\Models\VoucherRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The staff Vouchers page (slice 26a, docs/rules.md, Vouchers screen): what was issued, what is ready to use and what is used.
 * Read only. The one action on it, Resend email, is the route of slice 18b.
 */
class VoucherController extends Controller
{
    private const PER_PAGE = 10;

    /** [order by] per ?sort= key. */
    private const SORTS = [
        'code' => 'v.code',
        'name' => 'c.name',
        'order' => "coalesce(v.used_order_name, '')",
        'issued' => 'v.issued_at',
        'amount' => 'v.amount',
    ];

    /**
     * GET /api/vouchers (vouchers.view): one page of 10, 3 queries (auth, the status totals, the page).
     * Only `active` (Ready) and `used` vouchers are listed: a pending or failed one has no code to hand out. Without `requests.every`
     * (Admin, Logistics) a person sees only the vouchers of the requests they may see (`VoucherRequest::mine`, as the request list).
     * ?q= searches code, customer name, email and order; ?status=ready|used; ?sort= code|name|order|issued|amount with ?dir=; ?page=.
     * The three status totals follow the search, so the cards always match the list.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $q = trim((string) $request->query('q', ''));
        // `!` is the escape character: SQLite's LIKE has no default one, so say so for both databases
        $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $status = $request->query('status');
        $status = in_array($status, ['ready', 'used'], true) ? $status : null;

        $base = fn () => DB::table('vouchers as v')
            ->join('voucher_requests as r', 'r.id', '=', 'v.request_id')
            ->join('customers as c', 'c.id', '=', 'v.customer_id')
            ->whereNull('r.deleted_at')
            ->whereIn('v.status', ['active', 'used'])
            ->when(! $user->hasPermission('requests.every'), fn ($b) => $b->where(VoucherRequest::mine($user->id, 'r.')))
            ->when($q !== '', fn ($b) => $b->whereRaw(
                "(v.code like ? escape '!' or c.name like ? escape '!' or c.email like ? escape '!' or v.used_order_name like ? escape '!')",
                array_fill(0, 4, $like),
            ));

        $stats = $base()->selectRaw("count(*) as n, coalesce(sum(v.amount), 0) as amt, sum(case when v.status = 'used' then 1 else 0 end) as used_n, coalesce(sum(case when v.status = 'used' then v.amount else 0 end), 0) as used_amt")->first();
        $money = fn ($v) => bcadd((string) ($v ?? 0), '0', 2);
        $usedN = (int) $stats->used_n;
        $counts = [
            'all' => ['n' => (int) $stats->n, 'amt' => $money($stats->amt)],
            'used' => ['n' => $usedN, 'amt' => $money($stats->used_amt)],
        ];
        $counts['ready'] = ['n' => $counts['all']['n'] - $usedN, 'amt' => bcsub($counts['all']['amt'], $counts['used']['amt'], 2)];

        $total = $status === null ? $counts['all']['n'] : $counts[$status]['n'];
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, (int) $request->query('page', 1)), $pages);
        $sort = $request->query('sort');
        $sort = array_key_exists((string) $sort, self::SORTS) ? $sort : null; // no or unknown ?sort= is the start: Ready first, newest first
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';
        $canResend = $user->hasPermission('vouchers.resend');

        $rows = $base()
            ->leftJoin('users as u', 'u.id', '=', 'r.approved_by')
            ->when($status !== null, fn ($b) => $b->where('v.status', $status === 'used' ? 'used' : 'active'))
            ->when($sort === null,
                fn ($b) => $b->orderByRaw("case when v.status = 'used' then 1 else 0 end")->orderByDesc('v.issued_at'),
                fn ($b) => $b->orderByRaw(self::SORTS[$sort].' '.$dir)->orderByDesc('v.issued_at'))
            ->orderByDesc('v.id')
            ->forPage($page, self::PER_PAGE)
            ->get(['v.id', 'v.code', 'v.amount', 'v.status', 'v.issued_at', 'v.used_at', 'v.used_order_name', 'r.id as request_id', 'r.ticket_no', 'r.stage',
                'r.approved_at', 'c.name as customer', 'c.email', 'u.name as approver']);

        return response()->json([
            'vouchers' => $rows->map(fn ($v) => [
                'id' => $v->id,
                'code' => $v->code,
                'amount' => $money($v->amount),
                'used' => $v->status === 'used',
                'issued' => $v->issued_at ? Carbon::parse($v->issued_at)->toIso8601String() : null,
                'used_at' => $v->used_at ? Carbon::parse($v->used_at)->toIso8601String() : null,
                'order' => $v->used_order_name,
                'customer' => $v->customer,
                'email' => $v->email,
                'request' => $v->request_id,
                'ticket' => $v->ticket_no,
                'approver' => $v->approver,
                'approved_at' => $v->approved_at ? Carbon::parse($v->approved_at)->toIso8601String() : null,
                'resend' => $canResend && $v->status === 'active' && $v->stage === 'issued', // the same test as the resend route (it checks the rest)
            ])->values(),
            'counts' => $counts,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ]);
    }
}
