<?php

namespace App\Http\Controllers;

use App\Jobs\SyncOrderDrs;
use App\Models\IssueType;
use App\Support\Preview;
use App\Support\SettingRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * The customer's own orders (slice 34b, docs/rules.md, Orders): `auth:customer` only, no permission box, no staff view.
 * GET /api/my/orders: 2 queries (auth, the orders), 3 on a cold settings cache. The orders are the local copy SyncShopifyOrders keeps:
 * nothing here calls Shopify. One statement brings each order with the request filed on it (the newest that is not closed) and the
 * Vouchify codes used on it. A customer with no Shopify ID has no orders (1 query). Cancelled orders are left out.
 * The tester's customer preview (`Preview::of`) swaps in another customer's orders, with no Report a problem.
 * `?q=` (slice 34s) searches every kept order of the customer, in the same statement: order number ("CRS45500", "45500", "#CRS45500"),
 * an item name, or a Vouchify code used on it. % and _ are taken literally.
 * Steps: Placed, Packed (paid), On the way (fulfilled), Delivered (the first DR BOS received, kept by SyncOrderDrs, slice 34c).
 */
class MyOrderController extends Controller
{
    // ponytail: newest 200 only; a page of them when a customer passes that
    private const MAX = 200;

    public function __invoke(Request $request): JsonResponse
    {
        $me = $request->user();
        $preview = Preview::of($me); // the tester's customer preview: another customer's orders, read only (no query)
        $customerId = $preview['id'] ?? $me->id;
        $shopifyId = $preview ? $preview['shopify'] : $me->shopify_customer_id;
        if ($shopifyId === null) {
            return response()->json(['orders' => [], 'customer' => $preview['name'] ?? $me->name]);
        }

        // the request on each order: the newest of the customer's own that is not closed (the prototype's reqOf)
        $open = DB::table('voucher_requests')->selectRaw('shopify_order_name, max(id) as rid')
            ->where('customer_id', $customerId)->whereNull('deleted_at')->where('source', '<>', 'import')
            ->whereNotIn('stage', ['rejected', 'covered'])->whereNotNull('shopify_order_name')->groupBy('shopify_order_name');

        $q = mb_substr(ltrim(trim((string) $request->query('q', '')), '#'), 0, 50);
        $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        $rows = DB::table('orders as o')
            ->leftJoinSub($open, 'x', 'x.shopify_order_name', '=', 'o.name')
            ->leftJoin('voucher_requests as r', 'r.id', '=', 'x.rid')
            ->where('o.shopify_customer_id', $shopifyId)
            ->whereNull('o.cancelled_at')
            // ponytail: items is the JSON text, so a SKU or a price in it can match too; json_search when that annoys anyone
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->whereRaw("o.name like ? escape '!'", [$like])
                ->orWhereRaw("lower(o.items) like ? escape '!'", [mb_strtolower($like)]) // items is utf8mb4_bin (JSON) on MariaDB: case-sensitive
                ->orWhereRaw("exists (select 1 from vouchers v where v.customer_id = ? and v.used_order_name = o.name and v.code like ? escape '!')", [$customerId, $like])))
            ->orderByDesc('o.placed_at')
            ->limit(self::MAX)
            ->select(['o.name', 'o.placed_at', 'o.financial_status', 'o.fulfilled_at', 'o.delivered_on', 'o.last_delivered_on', 'o.subtotal', 'o.discounts', 'o.total', 'o.items',
                'r.id as rid', 'r.ticket_no', 'r.stage', 'r.pcs_claimed', 'r.issue_type_id'])
            ->selectRaw('(select group_concat(v.code) from vouchers v where v.customer_id = ? and v.used_order_name = o.name) as codes', [$customerId])
            ->get();

        $set = SettingRules::all();
        $since = $set['report_window_on'] ? now()->subDays($set['report_window_days']) : null;
        $canFile = ! $preview && Route::has('my.file') && $me->hasPermission('requests.add'); // never as the previewed customer
        $types = $rows->contains(fn ($o) => $o->rid) ? array_column(IssueType::cached(), 'name', 'id') : []; // only when a request shows

        // `customer`: the name on the receipt (the previewed customer's in a preview); no query
        return response()->json(['orders' => $rows->map(fn ($o) => self::row($o, $types, $canFile, $since))->values(), 'customer' => $preview['name'] ?? $me->name]);
    }

    /**
     * GET /api/my/orders/{name}/drs (slice 34d): the DRs of one of the customer's own orders, for the filing form's "Which delivery?". 2 queries
     * (auth, one select); no Shopify ID: 1. Another customer's or an unknown order is an empty list, never a 404, so nobody learns it exists.
     * `filed`: a request holds that DR (deleted ones too: the unique index still blocks them), the customer has filed it themselves (QA-07), or
     * the DR already has a voucher (QA-03): filing it is refused; no ticket, it may be another's. Matched as written: another spelling of it
     * is refused only when sent.
     */
    public function drs(Request $request, string $name): JsonResponse
    {
        $me = $request->user();
        if ($me->shopify_customer_id === null) {
            return response()->json(['drs' => []]);
        }

        $rows = DB::table('order_drs as d')
            ->join('orders as o', 'o.name', '=', 'd.shopify_order_name')
            ->where('o.shopify_customer_id', $me->shopify_customer_id)
            ->where('d.shopify_order_name', strtoupper(ltrim($name, '#')))
            ->orderByRaw('d.received_on is null, d.received_on, d.dr_no') // dated first, oldest first
            ->selectRaw('d.dr_no, d.received_on, (exists (select 1 from voucher_requests v where v.dr_no = d.dr_no
                    and (v.customer_dr is not null or (v.dr_key is not null and v.customer_id = ?)))
                or exists (select 1 from vouchers w where w.dr_no = d.dr_no)) as filed', [$me->id])
            ->get();

        return response()->json(['drs' => $rows->map(fn ($d) => ['dr' => $d->dr_no, 'received' => $d->received_on ? substr((string) $d->received_on, 0, 10) : null, 'filed' => (bool) $d->filed])->values()]);
    }

    /** @param array<int, string> $types issue type names by id */
    private static function row(object $o, array $types, bool $canFile, ?Carbon $since): array
    {
        $fulfilled = $o->fulfilled_at ? Carbon::parse($o->fulfilled_at) : null;
        $paid = in_array($o->financial_status, ['PAID', 'PARTIALLY_REFUNDED', 'REFUNDED'], true);

        return [
            'name' => $o->name,
            'placed_at' => Carbon::parse($o->placed_at)->toIso8601String(),
            'fulfilled_at' => $fulfilled?->toIso8601String(),
            'paid' => $paid,
            'delivered_on' => $o->delivered_on ? Carbon::parse($o->delivered_on)->toIso8601String() : null,
            // the dots that are lit, the next one is "now" (as on the Requests list): fulfilled lights Placed and Packed, On the way is now;
            // delivered lights all four
            'at' => $o->delivered_on ? 4 : ($fulfilled ? 2 : 1),
            'state' => $o->delivered_on ? 'delivered' : ($fulfilled ? 'way' : 'packing'),
            'subtotal' => bcadd((string) $o->subtotal, '0', 2), // DECIMAL as a string: no float touches the money
            'discounts' => bcadd((string) $o->discounts, '0', 2),
            'total' => bcadd((string) $o->total, '0', 2),
            'codes' => $o->codes ? explode(',', $o->codes) : [],
            // title, qty, price and amount only: the SKU stays in the copy (slice 34h)
            'items' => array_map(fn ($i) => ['title' => $i['title'], 'qty' => $i['qty'], 'price' => $i['price'], 'amount' => bcmul((string) $i['price'], (string) $i['qty'], 2)], json_decode($o->items, true)),
            'request' => $o->rid ? ['id' => $o->rid, 'ticket' => $o->ticket_no, 'stage' => $o->stage, 'pcs' => $o->pcs_claimed, 'issue' => $types[$o->issue_type_id] ?? ''] : null,
            // Report a problem: fulfilled, nothing filed on it yet, inside the window from the latest delivery (or the window is off), and the
            // Customer role may file
            'can_report' => $canFile && $fulfilled !== null && ! $o->rid && SyncOrderDrs::reportOpen($o->last_delivered_on, $fulfilled, $since),
        ];
    }
}
