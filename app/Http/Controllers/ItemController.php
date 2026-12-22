<?php

namespace App\Http\Controllers;

use App\Jobs\SyncItems;
use App\Models\ActivityLog;
use App\Models\VoucherRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The Items screen (slice 19b and 19c, docs/rules.md, Items): the BOS items with how often each is claimed. Read only; the one
 * write is the Sync button, which only queues the job that copies BOS (a page never calls BOS).
 */
class ItemController extends Controller
{
    private const PER_PAGE = 25;

    /** A claim that counts: not deleted, not rejected or covered, and a line with returned pieces (as the Dashboard's "Which eggs"). */
    private const COUNTED = "r%1\$s.deleted_at is null and r%1\$s.stage not in ('rejected', 'covered') and l%1\$s.pcs > 0";

    /** [order by] per ?sort= key; `n`, `pcs`, `amt` and `last` come from the claim counts joined as `s`. */
    private const SORTS = [
        'name' => 'items.name',
        'type' => 'items.type',
        'n' => 'coalesce(s.n, 0)',
        'pcs' => 'coalesce(s.pcs, 0)',
        'amt' => 'coalesce(s.amt, 0)',
        'last' => "coalesce(s.last_at, '')",
    ];

    /**
     * GET /api/items (items.view): one page of 25, 3 queries (auth, totals, page).
     * ?q= searches name, code and type; ?show=claimed keeps the items that were claimed; ?sort= is name, type, n, pcs, amt or
     * last with ?dir=asc|desc (the start is Amount, biggest first); ?page= pages. Claims and pieces count requests that are not
     * rejected or covered; Amount adds the BOS line amounts of issued and used requests (a voucher covers a whole request).
     */
    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        // `!` is the escape character: SQLite's LIKE has no default one, so say so for both databases
        $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $conds = array_filter([
            $q === '' ? null : "(items.name like ? escape '!' or items.code like ? escape '!' or items.type like ? escape '!')",
            $request->query('show') === 'claimed' ? 's.n is not null' : null,
        ]);
        $cond = $conds ? implode(' and ', $conds) : '1 = 1';
        $args = $q === '' ? [] : array_fill(0, 3, $like);

        // the claim numbers of each item, in one grouped read of request_lines (indexed on item_code)
        $counts = fn () => DB::table('request_lines as l')
            ->join('voucher_requests as r', 'r.id', '=', 'l.request_id')
            ->whereRaw(sprintf(self::COUNTED, ''))
            ->groupBy('l.item_code')
            ->selectRaw("l.item_code, count(distinct l.request_id) as n, sum(l.pcs) as pcs, sum(case when r.stage in ('issued', 'used') then l.amount else 0 end) as amt, max(r.created_at) as last_at");
        $claims = sprintf('(select count(distinct l2.request_id) from request_lines l2 join voucher_requests r2 on r2.id = l2.request_id where '.self::COUNTED.')', '2');

        $stats = DB::table('items')
            ->leftJoinSub($counts(), 's', 's.item_code', '=', 'items.code')
            ->selectRaw("count(*) as n, sum(case when {$cond} then 1 else 0 end) as hit, sum(case when s.n is not null then 1 else 0 end) as claimed, sum(s.pcs) as pcs, sum(s.amt) as amt, max(items.synced_at) as synced, {$claims} as claims, (select status from sync_runs where type = 'items' order by started_at desc limit 1) as run, (select started_at from sync_runs where type = 'items' order by started_at desc limit 1) as run_at", $args)
            ->first();
        $total = (int) $stats->hit;
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, (int) $request->query('page', 1)), $pages);
        $sort = $request->query('sort');
        $sort = array_key_exists((string) $sort, self::SORTS) ? $sort : null; // no or unknown ?sort= is the start: Amount, biggest first
        $key = $sort ?? 'amt';
        $dir = $sort === null || $request->query('dir') === 'desc' ? 'desc' : 'asc';

        $rows = DB::table('items')
            ->leftJoinSub($counts(), 's', 's.item_code', '=', 'items.code')
            ->when($conds, fn ($query) => $query->whereRaw($cond, $args))
            ->orderByRaw(self::SORTS[$key].' '.$dir)
            ->orderBy('items.name')
            ->orderBy('items.id')
            ->forPage($page, self::PER_PAGE)
            ->select(['items.id', 'items.code', 'items.name', 'items.type', 'items.unit', 'items.pcs_per_unit',
                DB::raw('coalesce(s.n, 0) as n'), DB::raw('coalesce(s.pcs, 0) as pcs'), DB::raw('coalesce(s.amt, 0) as amt'), 's.last_at'])
            ->get();

        return response()->json([
            'items' => $rows->map(fn ($i) => ['id' => $i->id, 'code' => $i->code, 'name' => $i->name, 'type' => $i->type, 'unit' => $i->unit,
                'per' => $i->pcs_per_unit === null ? null : (string) (float) $i->pcs_per_unit, // 20.000 -> 20
                'n' => (int) $i->n, 'pcs' => (int) $i->pcs, 'amt' => (string) $i->amt,
                'last' => $i->last_at ? Carbon::parse($i->last_at)->toIso8601String() : null])->values(),
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'all' => (int) $stats->n,
            'claimed' => (int) $stats->claimed, // items that were claimed at least once
            'totals' => ['claims' => (int) $stats->claims, 'pcs' => (int) $stats->pcs, 'amt' => (string) ($stats->amt ?? '0')],
            'synced' => $stats->synced ? Carbon::parse($stats->synced)->toIso8601String() : null,
            'run' => $stats->run ? ['status' => $stats->run, 'at' => Carbon::parse($stats->run_at)->toIso8601String()] : null, // the last sync: running, done or failed (null before the first)
            'can' => ['sync' => $request->user()->can('items.sync')], // from the cached permissions: no query
        ]);
    }

    /**
     * GET /api/items/{code}/claims (items.view): the newest 5 requests that count for this item (same rule as the claim numbers),
     * 2 queries (auth, the rows). A request that holds the item on two lines is one row. An unknown code is an empty list.
     */
    public function claims(string $code): JsonResponse
    {
        $rows = DB::table('request_lines as l')
            ->join('voucher_requests as r', 'r.id', '=', 'l.request_id')
            ->join('customers as c', 'c.id', '=', 'r.customer_id')
            ->where('l.item_code', $code)
            ->whereRaw(sprintf(self::COUNTED, ''))
            ->groupBy('r.id', 'r.ticket_no', 'r.stage', 'r.created_at', 'c.name')
            ->orderByDesc('r.created_at')
            ->orderByDesc('r.id')
            ->limit(5)
            ->selectRaw('r.id, r.ticket_no, r.stage, c.name as customer, sum(l.pcs) as pcs')
            ->get();

        return response()->json(['items' => $rows->map(fn ($r) => [
            'id' => $r->id, 'ticket' => $r->ticket_no, 'customer' => $r->customer, 'pcs' => (int) $r->pcs,
            'stage' => $r->stage, 'label' => VoucherRequest::STAGE_LABELS[$r->stage] ?? $r->stage,
        ])->values()]);
    }

    /**
     * POST /api/items/sync (items.sync): asks for a BOS refresh. Nothing is read here: it logs who asked and puts `SyncItems` on the
     * queue (the cron's queue:work runs it within about a minute). 3 queries (auth, log, the queue row). A second click within 60
     * seconds is answered 202 `queued: false` with no write: the lock lives in the file cache.
     */
    public function sync(Request $request): JsonResponse
    {
        if (! Cache::add('items-sync-queued', 1, 60)) {
            return response()->json(['queued' => false, 'message' => 'A sync is already on its way.'], 202);
        }

        ActivityLog::record('item.sync_requested', 'user', $request->user()->id, null, null, $request->ip());
        SyncItems::dispatch();

        return response()->json(['queued' => true], 202);
    }
}
