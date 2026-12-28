<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The API logs screen (slice 24b, docs/rules.md, Logging): a read-only list of the calls Vouchify made to Shopify, the ERP, email and Google Drive (slice 12c),
 * newest first, written by the jobs that make them (`App\Support\ApiLog`). No write route: a call is never edited or removed.
 */
class ApiLogController extends Controller
{
    private const PER_PAGE = 100;

    private const STEP = 50;

    private const MAX_PER = 500;

    private const SYSTEMS = ['shopify', 'erp', 'email', 'google']; // google: the old form photos in Drive (slice 12c)

    /** `!` is the escape character: SQLite's LIKE has no default one, so say so for both databases. */
    private function like(string $q): string
    {
        return '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    /**
     * GET /api/api-logs (api.view): 3 queries (auth, the counts, the page).
     * ?period=1|7|30|all (the last 24 hours, 7 or 30 days, or everything; default 7); ?system=shopify|erp|email|google|err ("err" = failed
     * calls); ?q= searches the call, the endpoint, the request number and the JSON that was sent (so a voucher code finds its calls);
     * ?per= (100 to 500) is how many rows to show ("Show 50 more" asks for 50 more than before).
     * `counts` (the chips) follow the search and the period but not the chip; `totals` follow no filter (calls and failed calls in the
     * last 24 hours, their average time).
     */
    public function index(Request $request): JsonResponse
    {
        $period = in_array($request->query('period'), ['1', '30', 'all'], true) ? $request->query('period') : '7';
        $system = in_array($request->query('system'), [...self::SYSTEMS, 'err'], true) ? $request->query('system') : null;
        $per = min(max((int) $request->query('per', self::PER_PAGE), 1), self::MAX_PER);
        $q = trim((string) $request->query('q', ''));

        $now = Carbon::now();
        $day = $now->copy()->subDay();
        $start = match ($period) {
            '1' => $day, '30' => $now->copy()->subDays(30), 'all' => null, default => $now->copy()->subDays(7),
        };
        // the totals look back 24 hours whatever the period is
        $floor = $start === null ? null : ($start->lt($day) ? $start : $day);

        [$where, $binds] = ['1 = 1', []];
        if ($start) {
            $where .= ' and a.created_at >= ?';
            $binds[] = $start->toDateTimeString();
        }
        if ($q !== '') {
            $where .= " and (a.call like ? escape '!' or a.endpoint like ? escape '!' or a.request like ? escape '!' or r.ticket_no like ? escape '!')";
            array_push($binds, ...array_fill(0, 4, $this->like($q)));
        }
        $d = $day->toDateTimeString();

        // one pass over the period: per system, how many match, how many of those failed, and the last 24 hours' calls, failures and time
        // (the ticket is joined only for a search, so without one the index alone answers, QA-14)
        $stats = DB::table('api_logs as a')
            ->when($q !== '', fn ($b) => $b->leftJoin('voucher_requests as r', 'r.id', '=', 'a.request_id'))
            ->when($floor, fn ($b) => $b->where('a.created_at', '>=', $floor->toDateTimeString()))
            ->selectRaw(
                "a.system, sum(case when {$where} then 1 else 0 end) as n, sum(case when {$where} and a.ok = 0 then 1 else 0 end) as bad,"
                .' sum(case when a.created_at >= ? then 1 else 0 end) as day, sum(case when a.created_at >= ? and a.ok = 0 then 1 else 0 end) as day_bad,'
                .' sum(case when a.created_at >= ? then a.duration_ms else 0 end) as day_ms',
                [...$binds, ...$binds, $d, $d, $d],
            )->groupBy('a.system')->get()->keyBy('system');

        $counts = ['all' => (int) $stats->sum('n')];
        foreach (self::SYSTEMS as $s) {
            $counts[$s] = (int) ($stats[$s]->n ?? 0);
        }
        $counts['err'] = (int) $stats->sum('bad');
        $dayN = (int) $stats->sum('day');

        $rows = DB::table('api_logs as a')
            ->leftJoin('voucher_requests as r', 'r.id', '=', 'a.request_id')
            ->whereRaw($where, $binds)
            ->when($system === 'err', fn ($b) => $b->where('a.ok', false))
            ->when($system && $system !== 'err', fn ($b) => $b->where('a.system', $system))
            ->orderByDesc('a.created_at')->orderByDesc('a.id')
            ->limit($per + 1)
            ->get(['a.id', 'a.system', 'a.call', 'a.endpoint', 'a.status_code', 'a.duration_ms', 'a.ok', 'a.request_id', 'a.created_at', 'r.ticket_no']);

        return response()->json([
            'rows' => $rows->take($per)->map(fn ($e) => $this->row($e))->values(),
            'more' => $rows->count() > $per,
            'total' => $counts[$system ?? 'all'],
            'counts' => $counts,
            'totals' => ['calls' => $dayN, 'failed' => (int) $stats->sum('day_bad'), 'avg_ms' => $dayN ? (int) round($stats->sum('day_ms') / $dayN) : 0],
            'bos_api' => (bool) (config('services.azure_ra.url') && config('services.azure_ra.key')), // set up or not; its last test is on Settings
            'step' => self::STEP,
        ]);
    }

    /** GET /api/api-logs/{id} (api.view): one call with what was sent and what came back, 2 queries (404 for an unknown id). */
    public function show(int $id): JsonResponse
    {
        $e = DB::table('api_logs as a')
            ->leftJoin('voucher_requests as r', 'r.id', '=', 'a.request_id')
            ->where('a.id', $id)
            ->first(['a.id', 'a.system', 'a.call', 'a.endpoint', 'a.status_code', 'a.duration_ms', 'a.ok', 'a.request_id', 'a.created_at', 'a.request', 'a.response', 'r.ticket_no']);
        abort_if($e === null, 404);

        return response()->json($this->row($e) + [
            'sent' => json_decode((string) $e->request, true),
            'received' => json_decode((string) $e->response, true),
            // Shopify answered 200 but said no: the screen explains why it counts as failed
            'user_errors' => ! $e->ok && $e->status_code === 200 && str_contains((string) $e->response, '"userErrors":[{'),
        ]);
    }

    /** One call as the list shows it. */
    private function row(object $e): array
    {
        return [
            'id' => (int) $e->id,
            'at' => Carbon::parse($e->created_at)->toIso8601String(),
            'system' => $e->system,
            'call' => $e->call,
            'endpoint' => $e->endpoint,
            'code' => $e->status_code === null ? null : (int) $e->status_code,
            'ms' => (int) $e->duration_ms,
            'ok' => (bool) $e->ok,
            'request' => $e->request_id && $e->ticket_no ? ['id' => (int) $e->request_id, 'ticket' => $e->ticket_no] : null,
        ];
    }
}
