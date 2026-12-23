<?php

namespace App\Http\Controllers;

use App\Models\IssueType;
use App\Support\Preview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A customer's own vouchers (slice 32a, `auth:customer`, `vouchers.view` of the Customer role).
 * GET /api/my/vouchers?q=&ready=&used=: 3 queries (auth, the totals in one aggregate, the tickets in one union).
 * Scope: the signed-in customer's `customer_id`, only `active` (shown as ready) and `used` vouchers (a pending or failed one has no code
 * to hand out yet: docs/rules.md, Vouchers), of requests that are not deleted. Vouchers of imported requests are included (the user's
 * decision, 2026-12-22: the code works in Shopify). Never a BOS or ERP field, the approver or a staff name. The totals count every voucher;
 * `ready` and `used` list the newest N (`?ready=` 50 and `?used=` 20 to start; the page asks for 50 / 20 more) and their `total` follows ?q=.
 */
class MyVoucherController extends Controller
{
    private const READY = 50;

    private const USED = 20;

    private const MAX = 500;

    /** Show the search box once a customer holds more than this many vouchers. */
    private const SEARCH_FROM = 8;

    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        // `!` is the escape character: SQLite's LIKE has no default one, so say so for both databases
        $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $limit = fn (string $key, int $start) => min(max((int) $request->query($key, $start), 1), self::MAX);
        $readyLimit = $limit('ready', self::READY);
        $usedLimit = $limit('used', self::USED);

        $whose = Preview::of($request->user())['id'] ?? $request->user()->id; // the tester's customer preview: another customer's, read only
        $mine = fn () => DB::table('vouchers as v')
            ->join('voucher_requests as r', 'r.id', '=', 'v.request_id')
            ->where('v.customer_id', $whose)
            ->whereIn('v.status', ['active', 'used'])
            ->whereNull('r.deleted_at');

        // the totals ignore the search (the whole wallet); the "match" columns follow it (how many the list can show)
        $hit = $q === '' ? '1 = 1' : "(v.code like ? escape '!' or v.used_order_name like ? escape '!')";
        $bind = $q === '' ? [] : [$like, $like];
        $s = $mine()->selectRaw(
            "coalesce(sum(case when v.status = 'active' then 1 else 0 end), 0) as ready_n,
             coalesce(sum(case when v.status = 'active' then v.amount else 0 end), 0) as ready_amt,
             coalesce(sum(case when v.status = 'used' then 1 else 0 end), 0) as used_n,
             coalesce(sum(case when v.status = 'used' then v.amount else 0 end), 0) as used_amt,
             coalesce(sum(case when v.status = 'active' and {$hit} then 1 else 0 end), 0) as ready_hit,
             coalesce(sum(case when v.status = 'used' and {$hit} then 1 else 0 end), 0) as used_hit",
            [...$bind, ...$bind],
        )->first();

        $cols = ['v.id', 'v.code', 'v.amount', 'v.issued_at', 'v.used_at', 'v.used_order_name', 'r.pcs_claimed', 'r.issue_type_id'];
        $part = fn (string $status, string $by, int $n) => $mine()
            ->where('v.status', $status)
            ->when($q !== '', fn ($b) => $b->whereRaw("(v.code like ? escape '!' or v.used_order_name like ? escape '!')", [$like, $like]))
            ->orderByDesc($by)->orderByDesc('v.id')->limit($n)
            ->select($cols)->selectRaw('? as part', [$status]);
        $rows = $part('active', 'v.issued_at', $readyLimit)->unionAll($part('used', 'v.used_at', $usedLimit))->get();

        $types = array_column(IssueType::cached(), 'name', 'id');
        $item = fn ($v) => [
            'id' => $v->id,
            'code' => $v->code,
            'amount' => self::money($v->amount),
            'pcs' => $v->pcs_claimed,
            'issue' => $types[$v->issue_type_id] ?? '',
            'issued_at' => $v->issued_at ? Carbon::parse($v->issued_at)->toIso8601String() : null,
            'used_at' => $v->used_at ? Carbon::parse($v->used_at)->toIso8601String() : null,
            'order' => $v->used_order_name,
        ];

        $ready = self::money($s->ready_amt);
        $used = self::money($s->used_amt);

        return response()->json([
            'counts' => [
                'ready' => ['n' => (int) $s->ready_n, 'amt' => $ready],
                'used' => ['n' => (int) $s->used_n, 'amt' => $used],
                'issued' => bcadd($ready, $used, 2),
                'search' => $s->ready_n + $s->used_n > self::SEARCH_FROM, // the page shows its search box
            ],
            'ready' => ['items' => $rows->where('part', 'active')->map($item)->values(), 'total' => (int) $s->ready_hit],
            'used' => ['items' => $rows->where('part', 'used')->map($item)->values(), 'total' => (int) $s->used_hit],
        ]);
    }

    /** DECIMAL as a 2-decimal string: no float touches the money. */
    public static function money(mixed $v): string
    {
        return bcadd((string) ($v ?? 0), '0', 2);
    }
}
