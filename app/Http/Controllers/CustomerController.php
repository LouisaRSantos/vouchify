<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Customer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/customers: find or create a customer by email, so a request can be filed for them.
 * Queries: new customer 3 (auth, insert, log). Existing 3 (auth, failed insert, select). No check before the
 * insert: the unique email index decides (docs/optimization.md).
 * A customer made here has no Shopify ID yet; the Shopify customer sync matches it by email later (slice 11).
 */
class CustomerController extends Controller
{
    private const PER_PAGE = 25;

    /**
     * GET /api/customers (customers.view): one page of 25 for the Customers screen, 3 queries (auth, counts, page).
     * ?q= searches name, email, store code and Shopify ID; ?sort= is name, store or id with ?dir=asc|desc; ?page= pages.
     * `all` is every customer, `total` the ones matching the search, `synced` the newest Shopify sync (docs/rules.md, Customers).
     */
    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        // `!` is the escape character: SQLite's LIKE has no default one, so say so for both databases
        $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $match = "(name like ? escape '!' or email like ? escape '!' or store_code like ? escape '!' or shopify_customer_id like ? escape '!')";
        $args = array_fill(0, 4, $like);

        // BOS codes (slice 15c): ?codes=unconfirmed (has a code nobody confirmed) or none (no code) narrows the list
        $unconfirmed = 'exists (select 1 from customer_bos_codes b where b.customer_id = customers.id and b.confirmed_at is null)';
        $none = 'not exists (select 1 from customer_bos_codes b where b.customer_id = customers.id)';
        $filter = ['unconfirmed' => $unconfirmed, 'none' => $none][$request->query('codes')] ?? null;
        $conds = array_filter([$q === '' ? null : $match, $filter]);
        $cond = $conds ? implode(' and ', $conds) : '1 = 1';
        $condArgs = $q === '' ? [] : $args;

        $stats = DB::table('customers')
            ->selectRaw("count(*) as n, sum(case when {$cond} then 1 else 0 end) as hit, max(synced_at) as synced, sum(case when {$unconfirmed} then 1 else 0 end) as unconfirmed, sum(case when {$none} then 1 else 0 end) as nocode", $condArgs)
            ->first();
        $total = (int) $stats->hit;
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, (int) $request->query('page', 1)), $pages);
        $sort = $request->query('sort');
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';

        $items = DB::table('customers')
            ->when($conds, fn ($query) => $query->whereRaw($cond, $condArgs))
            ->when($sort === 'store', fn ($query) => $query->orderByRaw('store_code is null')->orderBy('store_code', $dir))
            ->when($sort === 'id', fn ($query) => $query->orderByRaw('shopify_customer_id is null')->orderByRaw("length(shopify_customer_id) {$dir}")->orderBy('shopify_customer_id', $dir))
            ->when(! in_array($sort, ['store', 'id'], true), fn ($query) => $query->orderBy('name', $dir))
            ->orderBy('id')
            ->forPage($page, self::PER_PAGE)
            ->select(['id', 'name', 'first_name', 'last_name', 'email', 'store_code', 'shopify_customer_id',
                DB::raw('(select count(*) from customer_bos_codes b where b.customer_id = customers.id) as codes'),
                DB::raw('(select count(*) from customer_bos_codes b where b.customer_id = customers.id and b.confirmed_at is null) as unconfirmed')])
            ->get();

        return response()->json([
            'items' => $items->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'first_name' => $c->first_name, 'last_name' => $c->last_name,
                'email' => $c->email, 'store_code' => $c->store_code, 'shopify_id' => $c->shopify_customer_id,
                'codes' => (int) $c->codes, 'unconfirmed' => (int) $c->unconfirmed])->values(),
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'all' => (int) $stats->n,
            'unconfirmed' => (int) $stats->unconfirmed, // customers with a code nobody confirmed
            'nocode' => (int) $stats->nocode, // customers with no code
            'synced' => $stats->synced ? Carbon::parse($stats->synced)->toIso8601String() : null,
        ]);
    }

    /**
     * GET /api/requests/customers?q= (requests.form): the filing form's customer picker (slice 4e). Up to 8 customers whose
     * name, email or store code contains `q` (2 characters or more, else an empty list and no query), best match first. 2 queries (auth,
     * the select). The leading `%` cannot use an index; the table is a couple of thousand rows (docs/optimization.md).
     */
    public function lookup(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['items' => []]);
        }
        // `!` is the escape character: SQLite's LIKE has no default one, so say so for both databases
        $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        $items = DB::table('customers')
            ->whereRaw("(name like ? escape '!' or email like ? escape '!' or store_code like ? escape '!')", [$like, $like, $like])
            // best match first: the name starts with it, then a word in the name does, then the email or store code starts with it
            ->orderByRaw(
                "case when name like ? escape '!' then 0 when name like ? escape '!' then 1 when email like ? escape '!' or store_code like ? escape '!' then 2 else 3 end",
                [$start = strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%', '% '.$start, $start, $start],
            )
            ->orderBy('name')
            ->orderBy('id')
            ->limit(8)
            ->get(['id', 'name', 'email', 'store_code']);

        return response()->json(['items' => $items->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'email' => $c->email, 'store_code' => $c->store_code])->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'email' => 'required|email|max:190',
        ], ['name.required' => "Enter the customer's name.", 'email.required' => "Enter the customer's email.", 'email.email' => 'Enter a valid email.']);

        $email = mb_strtolower(trim($data['email']));

        try {
            $customer = Customer::create(['email' => $email, 'name' => mb_strtoupper(trim($data['name']))]);
        } catch (UniqueConstraintViolationException) {
            // already on the list: keep their name as it is
            return response()->json(['customer' => Customer::where('email', $email)->first(['id', 'name', 'email'])]);
        }

        ActivityLog::record('customer.created', 'user', $request->user()->id, $customer, ['after' => ['name' => $customer->name, 'email' => $email]], $request->ip());

        return response()->json(['customer' => $customer->only(['id', 'name', 'email'])], 201);
    }
}
