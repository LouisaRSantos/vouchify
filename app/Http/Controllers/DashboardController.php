<?php

namespace App\Http\Controllers;

use App\Jobs\SendRequestEmails;
use App\Models\IssueType;
use App\Models\VoucherRequest;
use App\Support\SettingRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The admin Dashboard (docs/design.md, Dashboard). Three small endpoints that the page loads at the same time, so each
 * stays inside the budget of 3 queries (docs/optimization.md):
 *   index    3: auth, requests grouped by period/stage/issue, the 20 open requests that waited longest
 *   eggs     2: auth, pcs grouped by egg type
 *   vouchers 3: auth, approvals grouped by day, used codes grouped by day
 * ?days= is 7, 30 or 90 (30 when anything else). The period is whole days up to tonight's midnight (Asia/Manila), and
 * "before" is the same number of days just ahead of it. Money is DECIMAL text, never a float.
 * What is still open, waits longest or needs you leaves imported requests out: they are view only, the old sheet moves them
 * (QA-09). The totals count them.
 * Who may call them: dashboard.view (the route group), the same permission that turns Home into the Dashboard.
 */
class DashboardController extends Controller
{
    /** Stages still being worked on. `approved` is the moment between approving and the code existing. */
    private const OPEN = ['filed', 'returned', 'endorsed', 'approved'];

    private const CLOSED = ['rejected', 'covered'];

    /** A voucher is made within a minute or two, or tried again after 15: by then something is wrong. */
    private const STUCK_MINUTES = 30;

    /** @return array{0: int, 1: Carbon, 2: Carbon, 3: Carbon} days, the period start, tonight's midnight, the start of "before" */
    private function period(Request $request): array
    {
        $days = in_array((int) $request->query('days'), [7, 30, 90], true) ? (int) $request->query('days') : 30;
        $to = now()->startOfDay()->addDay();

        return [$days, $to->copy()->subDays($days), $to, $to->copy()->subDays(2 * $days)];
    }

    public function index(Request $request): JsonResponse
    {
        [$days, $from, , $p0] = $this->period($request);
        $user = $request->user();
        $open = "'".implode("','", self::OPEN)."'";

        // 1: 1 = this period, 0 = the one before, 2 = older but still open; per stage and issue, whether I endorsed it, and whether it is imported
        $rows = DB::table('voucher_requests')
            ->whereNull('deleted_at')
            ->whereRaw("(created_at >= ? or stage in ({$open}))", [$p0])
            ->groupByRaw('1, 2, 3, 4, 5')
            ->selectRaw(
                'case when created_at >= ? then 1 when created_at >= ? then 0 else 2 end as b, stage, issue_type_id, '
                ."coalesce(endorsed_by = ?, 0) as mine, source = 'import' as old, ".'count(*) as n, sum(pcs_claimed) as pcs, '
                .'(select min(created_at) from voucher_requests where deleted_at is null) as first_at, '
                // approved a while ago and still no voucher; mails that keep failing (QA-18: an outage shows here)
                ."sum(case when stage = 'approved' and (source <> 'import' or sheet_state = 'due') and approved_at < ? then 1 else 0 end) as stuck, "
                .'(select count(*) from request_emails where sent_at is null and attempts >= ? and created_at >= ?) as mails',
                [$from, $p0, $user->id, now()->subMinutes(self::STUCK_MINUTES), SendRequestEmails::MAX_ATTEMPTS, now()->subDays(SendRequestEmails::RETRY_DAYS)],
            )
            ->get();

        $claims = fn (int $b) => $rows->where('b', $b)->reject(fn ($r) => in_array($r->stage, self::CLOSED, true));
        $holding = ['review' => ['filed'], 'logistics' => ['endorsed', 'approved'], 'returned' => ['returned']];
        $sheet = SettingRules::sheetOpen(); // else a request from the old sheet is view only: it waits on nobody here
        $active = $rows->filter(fn ($r) => ($sheet || ! $r->old) && in_array($r->stage, self::OPEN, true));
        $names = array_column(IssueType::cached(), null, 'id');

        $why = $claims(1)->groupBy('issue_type_id')->map(fn ($g, $id) => [
            'name' => $names[$id]['name'] ?? '',
            'code' => $names[$id]['code'] ?? '',
            'pcs' => (int) $g->sum('pcs'),
        ])->sortByDesc('pcs')->values();

        // what waits on this person: filed ones for a verifier, endorsed ones for an approver who did not endorse them
        $canVerify = $user->hasPermission('requests.endorse');
        $canApprove = $user->approvesClaims();
        $mine = fn ($r) => ($canVerify && $r->stage === 'filed') || ($canApprove && $r->stage === 'endorsed' && ! $r->mine);
        $needN = (int) $active->filter($mine)->sum('n');

        // 2: the open requests that have waited longest since they last moved (the last stage change, else when filed); which 20 first,
        // then their names (QA-14)
        $longest = DB::table('voucher_requests as r')
            ->whereNull('r.deleted_at')
            ->whereIn('r.stage', self::OPEN)
            ->when(! $sheet, fn ($q) => $q->where('r.source', '!=', 'import'))
            ->orderBy('moved')
            ->orderBy('r.id')
            ->limit(20)
            ->select('r.id', DB::raw('coalesce((select max(e.created_at) from request_events e where e.request_id = r.id and e.to_stage is not null), r.created_at) as moved'));
        $waiting = DB::query()->fromSub($longest, 'w')
            ->join('voucher_requests as r', 'r.id', '=', 'w.id')
            ->leftJoin('customers as c', 'c.id', '=', 'r.customer_id')
            ->orderBy('w.moved')
            ->orderBy('w.id')
            ->get(['r.id', 'r.ticket_no', 'r.pcs_claimed', 'r.stage', 'r.endorsed_by', 'c.name as customer', 'w.moved']);

        return response()->json([
            'days' => $days,
            'from' => $from->toDateString(),
            // does the data reach back to the start of "before"? (the prototype: records go back that far)
            'compare' => $rows->isNotEmpty() && Carbon::parse($rows->first()->first_at)->lte($p0->copy()->addDay()),
            'claims' => ['n' => (int) $claims(1)->sum('n'), 'pcs' => (int) $claims(1)->sum('pcs'), 'prev_pcs' => (int) $claims(0)->sum('pcs')],
            'open' => collect($holding)->map(fn ($stages) => (int) $active->whereIn('stage', $stages)->sum('n'))->all(),
            'need' => [
                'n' => $needN,
                'oldest' => $waiting->first(fn ($r) => $mine((object) ['stage' => $r->stage, 'mine' => $r->endorsed_by === $user->id]))?->id,
            ],
            'stuck' => ['vouchers' => (int) $rows->sum('stuck'), 'mails' => (int) $rows->first()?->mails],
            'waiting' => $waiting->take(3)->map(fn ($r) => [
                'id' => $r->id,
                'ticket' => $r->ticket_no,
                'customer' => $r->customer,
                'pcs' => $r->pcs_claimed,
                'stage' => $r->stage,
                'status' => VoucherRequest::STAGE_LABELS[$r->stage],
                'moved' => Carbon::parse($r->moved)->toIso8601String(),
            ])->values(),
            'why' => $why,
        ]);
    }

    /**
     * Which eggs were claimed: BOS's returned lines per item (a customer names no SKU), and a claim BOS does not know
     * yet counts under "DR not on record" with its claimed pieces. The 6 biggest.
     */
    public function eggs(Request $request): JsonResponse
    {
        [$days, $from] = $this->period($request);

        $items = DB::table('voucher_requests as r')
            ->leftJoin('request_lines as l', 'l.request_id', '=', 'r.id')
            ->whereNull('r.deleted_at')
            ->where('r.created_at', '>=', $from)
            ->whereNotIn('r.stage', self::CLOSED)
            ->where(fn ($q) => $q->whereNull('l.id')->orWhere('l.pcs', '>', 0))
            ->groupByRaw('1')
            ->orderByDesc('pcs')
            ->orderBy('item')
            ->limit(6)
            ->selectRaw("coalesce(nullif(l.item_desc, ''), l.item_code, 'DR not on record') as item, sum(case when l.id is null then r.pcs_claimed else l.pcs end) as pcs")
            ->get();

        return response()->json([
            'days' => $days,
            'items' => $items->map(fn ($i) => ['name' => $i->item, 'pcs' => (int) $i->pcs])->values(),
        ]);
    }

    /**
     * What was approved, by day, for the cards and the running-totals chart. `series` has one point per day end, from
     * where the totals stood before the period (point 0) to tonight: issued so far (a) and used so far (b, from
     * `vouchers.used_at`, set by the usage sync).
     */
    public function vouchers(Request $request): JsonResponse
    {
        [$days, $from, $to, $p0] = $this->period($request);
        $seconds = DB::getDriverName() === 'sqlite'
            ? "(strftime('%s', approved_at) - strftime('%s', created_at))"
            : 'timestampdiff(second, created_at, approved_at)';

        // 'a' = before "before", 'b' = the "before" period, a date = a day of this period
        $rows = DB::table('voucher_requests')
            ->whereNull('deleted_at')
            ->whereNotNull('approved_at')
            ->whereNotNull('amount_approved')
            ->where('approved_at', '<', $to)
            ->groupByRaw('1')
            ->selectRaw(
                "case when approved_at < ? then 'a' when approved_at < ? then 'b' else date(approved_at) end as k, "
                ."count(*) as n, sum(amount_approved) as amt, sum({$seconds}) as secs",
                [$p0, $from],
            )
            ->get()
            ->keyBy('k');

        // the same buckets for the codes that were used, by the day the usage sync saw them used
        $usedRows = DB::table('vouchers')
            ->where('status', 'used')
            ->whereNotNull('used_at')
            ->where('used_at', '<', $to)
            ->groupByRaw('1')
            ->selectRaw("case when used_at < ? then 'a' when used_at < ? then 'b' else date(used_at) end as k, count(*) as n, sum(amount) as amt", [$p0, $from])
            ->get()
            ->keyBy('k');

        $money = fn ($v) => bcadd((string) ($v ?? 0), '0', 2);
        $amtOf = fn ($k) => $money($rows->get($k)?->amt);
        $usedOf = fn ($k) => $money($usedRows->get($k)?->amt);
        $before = bcadd($amtOf('a'), $amtOf('b'), 2);
        $usedBefore = bcadd($usedOf('a'), $usedOf('b'), 2);

        $series = [];
        $issued = $before;
        $used = $usedBefore;
        for ($i = 0; $i <= $days; $i++) {
            if ($i > 0) {
                $day = $from->copy()->addDays($i - 1)->toDateString();
                $issued = bcadd($issued, $amtOf($day), 2);
                $used = bcadd($used, $usedOf($day), 2);
            }
            $series[] = ['d' => $from->copy()->addDays($i)->subDay()->toDateString(), 'a' => $issued, 'b' => $used];
        }

        $cur = $rows->reject(fn ($r, $k) => $k === 'a' || $k === 'b');
        $n = (int) $cur->sum('n');
        $amt = $cur->reduce(fn ($c, $r) => bcadd($c, $money($r->amt), 2), '0.00');
        $prevAmt = $amtOf('b');
        $prevN = (int) $rows->get('b')?->n;
        $curUsed = $usedRows->reject(fn ($r, $k) => $k === 'a' || $k === 'b');
        $usedAmt = $curUsed->reduce(fn ($c, $r) => bcadd($c, $money($r->amt), 2), '0.00');

        return response()->json([
            'days' => $days,
            'approved' => ['n' => $n, 'amt' => $amt, 'diff' => bcsub($amt, $prevAmt, 2)],
            'used' => ['n' => (int) $curUsed->sum('n'), 'amt' => $usedAmt, 'diff' => bcsub($usedAmt, $usedOf('b'), 2)],
            // average seconds from filed to approved; null when there is nothing to average
            'avg_secs' => $n ? intdiv((int) $cur->sum('secs'), $n) : null,
            'prev_avg_secs' => $prevN ? intdiv((int) $rows->get('b')->secs, $prevN) : null,
            'series' => $series,
        ]);
    }
}
