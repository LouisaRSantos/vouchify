<?php

namespace App\Http\Controllers;

use App\Models\VoucherRequest;
use App\Support\SettingRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The staff Vouchers page (slices 26a and 26b, docs/rules.md, Vouchers screen): what was issued, what is ready to use and what is
 * used. Read only. The one action on it, Resend email, is the route of slice 18b.
 */
class VoucherController extends Controller
{
    private const PER_PAGE = 10;

    /** The most tickets one opened customer group shows (?per=), and the most customers one ?customers= filter takes. */
    private const MAX_PER = 50;

    private const MAX_CUSTOMERS = 50;

    /** The picker lists this many customers; typing narrows it. */
    private const PICKER = 30;

    /** One customer's vouchers added up, grouped by BY: `+ 0` keeps MySQL from walking the customer index and looking up every row (QA-14). */
    private const BY = 'v.customer_id + 0';

    private const GROUP = self::BY." as customer_id, count(*) as n, sum(v.amount) as total, sum(case when v.status = 'active' then v.amount else 0 end) as usable";

    /** [order by] per ?sort= key. */
    private const SORTS = [
        'code' => 'v.code',
        'name' => 'c.name',
        'order' => "coalesce(v.used_order_name, '')",
        'issued' => 'v.issued_at',
        'amount' => 'v.amount',
    ];

    /**
     * The vouchers this person may see, as a query to build on: only `active` (Ready) and `used` ones of requests that are not deleted
     * (a pending or failed voucher has no code to hand out). Without `requests.every` (Admin, Logistics) only the vouchers of the
     * requests they may see (`VoucherRequest::mine`, as the request list). Only `vouchers` as v is read here: a join on every row is
     * what made these lists slow (QA-14), so the totals count v alone and a page joins its own few rows. A search or a sort by name
     * joins the customers with a left join, so the database starts from the vouchers and not from every customer. And
     * `request_id + 0` keeps it from fetching the vouchers one by one, request after request.
     */
    private function visible(Request $request)
    {
        $user = $request->user();

        return DB::table('vouchers as v')
            ->whereIn('v.status', ['active', 'used'])
            ->when($user->hasPermission('requests.every'),
                fn ($b) => $b->whereNotIn('v.request_id', DB::table('voucher_requests')->whereNotNull('deleted_at')->select('id')),
                fn ($b) => $b->whereIn(DB::raw('v.request_id + 0'), DB::table('voucher_requests')->whereNull('deleted_at')->where(VoucherRequest::mine($user->id))->select('id')));
    }

    /** `!` is the escape character: SQLite's LIKE has no default one, so say so for both databases. */
    private function like(string $q): string
    {
        return '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    private function money(mixed $v): string
    {
        return bcadd((string) ($v ?? 0), '0', 2);
    }

    /**
     * GET /api/vouchers (vouchers.view): one page of 10, 3 queries (auth, the status totals, the page).
     * ?q= searches code, customer name, email and order; ?status=ready|used|flag (flag: Ready, at or above the `voucher_flag_amount` setting and not
     * marked as checked yet, "Needs a look"); ?customers=1,2 keeps those customers (at most 50);
     * ?days=7|30|90 keeps the vouchers issued in the last N days (today counts); ?sort= code|name|order|issued|amount with ?dir=;
     * ?page=; ?per= (1 to 50) sets the page size (an opened customer group asks for 50 of one customer's).
     * ?view=customers returns one row per customer instead (`groups`: totals and what is still usable), 10 a page, biggest usable first.
     * The three status totals follow the search and the customer and days filters, so the cards always match the list.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $q = trim((string) $request->query('q', ''));
        $status = $request->query('status');
        $status = in_array($status, ['ready', 'used', 'flag'], true) ? $status : null;
        // the flag amount comes from the settings cache (no query); it is a checked decimal, so it can sit in the SQL as it is
        $from = $this->money(SettingRules::cached('voucher_flag_amount'));
        $flag = "(v.status = 'active' and v.looked_at is null and v.amount >= {$from})";
        $customers = $this->ids($request->query('customers'));
        $days = (int) $request->query('days');
        $days = in_array($days, [7, 30, 90], true) ? $days : 0;
        $per = min(max((int) $request->query('per', self::PER_PAGE), 1), self::MAX_PER);
        $byCustomer = $request->query('view') === 'customers';

        $base = fn () => $this->visible($request)
            ->when($customers, fn ($b) => $b->whereIn('v.customer_id', $customers))
            // "the last 7 days" is today and the 6 days before it, in the store's time zone
            ->when($days, fn ($b) => $b->where('v.issued_at', '>=', Carbon::now()->startOfDay()->subDays($days - 1)->toDateTimeString()))
            ->when($q !== '', fn ($b) => $b->leftJoin('customers as c', 'c.id', '=', 'v.customer_id')->whereRaw(
                "(v.code like ? escape '!' or c.name like ? escape '!' or c.email like ? escape '!' or v.used_order_name like ? escape '!')",
                array_fill(0, 4, $this->like($q)),
            ));
        // not a plain `status = ?`: about half the vouchers match, and MySQL would still look each one up through the status index (QA-14)
        $statusIs = fn ($b) => $status === 'flag' ? $b->whereRaw($flag) : $b->whereRaw("(case when v.status = 'used' then 1 else 0 end) = ?", [$status === 'used' ? 1 : 0]);

        // the customers that have at least one voucher in the chosen status (only counted for the By customer view's pages)
        $groupsExpr = ! $byCustomer ? '0' : ($status === null ? 'count(distinct v.customer_id)' : ($status === 'flag' ? "count(distinct case when {$flag} then v.customer_id end)" : "count(distinct case when v.status = '".($status === 'used' ? 'used' : 'active')."' then v.customer_id end)"));
        $stats = $base()->selectRaw("count(*) as n, coalesce(sum(v.amount), 0) as amt, sum(case when v.status = 'used' then 1 else 0 end) as used_n, coalesce(sum(case when v.status = 'used' then v.amount else 0 end), 0) as used_amt, sum(case when {$flag} then 1 else 0 end) as flag_n, coalesce(sum(case when {$flag} then v.amount else 0 end), 0) as flag_amt, {$groupsExpr} as ncust")->first();
        $usedN = (int) $stats->used_n;
        $counts = [
            'all' => ['n' => (int) $stats->n, 'amt' => $this->money($stats->amt)],
            'used' => ['n' => $usedN, 'amt' => $this->money($stats->used_amt)],
        ];
        $counts['flag'] = ['n' => (int) $stats->flag_n, 'amt' => $this->money($stats->flag_amt)];
        $counts['ready'] = ['n' => $counts['all']['n'] - $usedN, 'amt' => bcsub($counts['all']['amt'], $counts['used']['amt'], 2)];

        $total = $byCustomer ? (int) $stats->ncust : ($status === null ? $counts['all']['n'] : $counts[$status]['n']);
        $pages = max(1, (int) ceil($total / $per));
        $page = min(max(1, (int) $request->query('page', 1)), $pages);

        $can = ['check' => $user->hasPermission('vouchers.check'), 'limit' => $user->hasPermission('settings.edit')];

        if ($byCustomer) {
            $rows = DB::query()
                ->fromSub($base()->when($status !== null, $statusIs)->groupByRaw(self::BY)->selectRaw(self::GROUP), 'g')
                ->leftJoin('customers as c', 'c.id', '=', 'g.customer_id') // left: grouped once, not once per customer
                ->orderByDesc('g.usable')->orderByDesc('g.total')->orderBy('c.name')->orderBy('c.id')
                ->forPage($page, $per)
                ->get(['c.id', 'c.name', 'c.email', 'g.n', 'g.total', 'g.usable']);

            return response()->json([
                'groups' => $rows->map(fn ($g) => [
                    'id' => $g->id, 'name' => $g->name, 'email' => $g->email, 'n' => (int) $g->n,
                    'total' => $this->money($g->total), 'usable' => $this->money($g->usable), 'used' => bcsub($this->money($g->total), $this->money($g->usable), 2),
                ])->values(),
                'vouchers' => [],
                'counts' => $counts, 'flag_from' => $from, 'can' => $can, 'page' => $page, 'pages' => $pages, 'total' => $total,
            ]);
        }

        $sort = $request->query('sort');
        $sort = array_key_exists((string) $sort, self::SORTS) ? $sort : null; // no or unknown ?sort= is the start: Ready first, newest first
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';
        $canResend = $user->hasPermission('vouchers.resend');

        $order = fn ($b) => $b
            ->when($sort === null,
                fn ($b) => $b->orderByRaw("case when v.status = 'used' then 1 else 0 end")->orderByDesc('v.issued_at'),
                fn ($b) => $b->orderByRaw(self::SORTS[$sort].' '.$dir)->orderByDesc('v.issued_at'))
            ->orderByDesc('v.id');

        // the page's ids first, then the joins for those rows only
        $ids = $order($base()->when($status !== null, $statusIs))
            ->when($sort === 'name' && $q === '', fn ($b) => $b->leftJoin('customers as c', 'c.id', '=', 'v.customer_id')) // a search has joined them already
            ->forPage($page, $per)
            ->select('v.id');
        $rows = $order(DB::query()->fromSub($ids, 'p')
            ->join('vouchers as v', 'v.id', '=', 'p.id')
            ->leftJoin('voucher_requests as r', 'r.id', '=', 'v.request_id')
            ->leftJoin('customers as c', 'c.id', '=', 'v.customer_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.approved_by')
            ->leftJoin('users as k', 'k.id', '=', 'v.looked_by'))
            ->get(['v.id', 'v.code', 'v.amount', 'v.status', 'v.issued_at', 'v.used_at', 'v.used_order_name', 'r.id as request_id', 'r.ticket_no', 'r.stage',
                'r.approved_at', 'r.auto_validated', 'r.source', 'c.name as customer', 'c.email', 'u.name as approver', 'v.looked_at', 'k.name as looker']);

        return response()->json([
            'vouchers' => $rows->map(fn ($v) => [
                'id' => $v->id,
                'code' => $v->code,
                'amount' => $this->money($v->amount),
                'used' => $v->status === 'used',
                'issued' => $v->issued_at ? Carbon::parse($v->issued_at)->toIso8601String() : null,
                'used_at' => $v->used_at ? Carbon::parse($v->used_at)->toIso8601String() : null,
                'order' => $v->used_order_name,
                'customer' => $v->customer,
                'email' => $v->email,
                'request' => $v->request_id,
                'ticket' => $v->ticket_no,
                // nobody's name on a match: the system approved it (never a sheet row, whose approver may not be known)
                'approver' => $v->approver ?? ($v->auto_validated && $v->approved_at && $v->source !== 'import' ? 'The system' : null),
                'flag' => $v->status === 'active' && $v->looked_at === null && bccomp($this->money($v->amount), $from, 2) >= 0,
                'looked' => $v->looked_at ? ['by' => $v->looker, 'at' => Carbon::parse($v->looked_at)->toIso8601String()] : null,
                'approved_at' => $v->approved_at ? Carbon::parse($v->approved_at)->toIso8601String() : null,
                'resend' => $canResend && $v->status === 'active' && $v->stage === 'issued', // the same test as the resend route (it checks the rest)
            ])->values(),
            'counts' => $counts,
            'flag_from' => $from,
            'can' => $can,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ]);
    }

    /**
     * GET /api/vouchers/customers?q= (vouchers.view): the Customer picker. The customers that have a visible voucher (same scope as the
     * list), by name, each with what is still usable and how many vouchers; at most 30, narrowed by ?q= (name or email). 2 queries.
     */
    public function customers(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $rows = DB::query()
            ->fromSub($this->visible($request)->groupByRaw(self::BY)->selectRaw(self::GROUP), 'g')
            ->leftJoin('customers as c', 'c.id', '=', 'g.customer_id') // left: grouped once, not once per customer
            ->when($q !== '', fn ($b) => $b->whereRaw("(c.name like ? escape '!' or c.email like ? escape '!')", array_fill(0, 2, $this->like($q))))
            ->orderBy('c.name')->orderBy('c.id')
            ->limit(self::PICKER)
            ->get(['c.id', 'c.name', 'c.email', 'g.n', 'g.usable']);

        return response()->json(['customers' => $rows->map(fn ($c) => [
            'id' => $c->id, 'name' => $c->name, 'email' => $c->email, 'n' => (int) $c->n, 'usable' => $this->money($c->usable),
        ])->values()]);
    }

    /** ?customers=1,2,3 as a list of ids: numbers only, no repeats, at most 50 (the rest are ignored). */
    private function ids(mixed $raw): array
    {
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        return array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)), fn ($i) => $i > 0))), 0, self::MAX_CUSTOMERS);
    }
}
