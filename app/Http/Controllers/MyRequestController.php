<?php

namespace App\Http\Controllers;

use App\Models\IssueType;
use App\Support\Preview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A customer's own requests (slice 31a, `auth:customer`, `requests.view` of the Customer role).
 * GET /api/my/requests?q=&page=: 3 queries (auth, how many match, one page of 10). Scope: the signed-in customer's `customer_id`, not
 * deleted, never `source = import`. Nothing from BOS or staff leaves here: no ERP field, no code, no internal note. The status line is
 * worded here, once, in customer terms ("Checked by the system", never BOS: docs/rules.md, Roles).
 */
class MyRequestController extends Controller
{
    private const PER_PAGE = 10;

    /** How far the four progress dots go, by stage (-1: a closed request lights none). */
    private const DOTS = ['filed' => 1, 'returned' => 1, 'endorsed' => 2, 'approved' => 3, 'issued' => 4, 'used' => 4, 'rejected' => -1, 'covered' => -1];

    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        // `!` is the escape character: SQLite's LIKE has no default one, so say so for both databases
        $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $mine = fn () => DB::table('voucher_requests as r')
            ->where('r.customer_id', Preview::of($request->user())['id'] ?? $request->user()->id) // the tester's preview: another customer's, read only
            ->whereNull('r.deleted_at')
            ->where('r.source', '<>', 'import')
            ->when($q !== '', fn ($query) => $query->whereRaw("(r.ticket_no like ? escape '!' or r.dr_no like ? escape '!' or r.shopify_order_name like ? escape '!')", [$like, $like, $like]));

        $total = $mine()->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, (int) $request->query('page', 1)), $pages);

        $types = array_column(IssueType::cached(), 'name', 'id');
        $items = $mine()
            ->leftJoin('users as s', 's.id', '=', 'r.account_specialist_id')
            ->leftJoin('vouchers as v', 'v.request_id', '=', 'r.id')
            ->orderByDesc('r.id')
            ->forPage($page, self::PER_PAGE)
            ->get(['r.id', 'r.ticket_no', 'r.issue_type_id', 'r.pcs_claimed', 'r.stage', 'r.remarks', 'r.amount_approved', 'r.created_at',
                's.name as specialist', 'v.used_order_name', 'v.used_at']);

        return response()->json([
            'items' => $items->map(fn ($r) => self::row($r, $types))->values(),
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ]);
    }

    /**
     * One request as the customer's list shows it (also the Home's "Requests in progress", slice 32b). $r carries id, ticket_no,
     * issue_type_id, pcs_claimed, stage, remarks, amount_approved, created_at, specialist, used_order_name and used_at.
     *
     * @param  array<int, string>  $types  issue type names by id
     * @return array<string, mixed>
     */
    public static function row(object $r, array $types): array
    {
        return [
            'id' => $r->id,
            'ticket' => $r->ticket_no,
            'pcs' => $r->pcs_claimed,
            'issue' => $types[$r->issue_type_id] ?? '',
            'stage' => $r->stage,
            'at' => self::DOTS[$r->stage] ?? -1, // the dots that are lit, the next one is "now"; -1: closed, none is
            'line' => self::line($r),
            // the note staff wrote for the customer: only a returned or closed request carries one (`remarks` of a filed request
            // can be Logistics' note to the account specialist)
            'remarks' => in_array($r->stage, ['returned', 'rejected'], true) ? $r->remarks : null,
            'filed_at' => $r->created_at ? Carbon::parse($r->created_at)->toIso8601String() : null,
        ];
    }

    /** What is happening to this request, in the customer's words. */
    private static function line(object $r): string
    {
        // DECIMAL as a string, the commas put in by hand: no float touches the money
        $peso = fn () => '₱'.preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', explode('.', bcadd((string) $r->amount_approved, '0', 2))[0]).'.'.explode('.', bcadd((string) $r->amount_approved, '0', 2))[1];

        return match ($r->stage) {
            'filed' => ($r->specialist ? explode(' ', trim($r->specialist))[0] : 'We').($r->specialist ? ' is' : '’re').' checking it',
            'returned' => 'Needs a fix from you',
            'endorsed' => 'Logistics is setting the amount',
            'approved' => 'Approved. Your voucher is being made',
            'issued' => $r->amount_approved === null ? 'Voucher ready' : $peso().' voucher ready',
            'used' => $r->used_order_name ? "Used on order {$r->used_order_name}" : ($r->used_at ? 'Used on '.Carbon::parse($r->used_at)->format('M j') : 'Used'),
            'rejected' => 'Closed',
            default => 'Closed. Another request covers this delivery',
        };
    }
}
