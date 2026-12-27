<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\VoucherRequest;
use App\Support\Preview;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One of a customer's own requests (slice 31b; `auth:customer`, `requests.view` of the Customer role). Scope everywhere: their
 * `customer_id`, not deleted, never `source = import`; an id that is not theirs is a 404 and never says whether it exists.
 *
 * show 2 queries (auth, the request with its voucher and the Previous / Next position as scalar subselects), history 2 (auth, the events
 * joined to the ownership check), photos 2, photo 2 (the file is read from disk). Nothing from BOS or staff leaves here: no ERP
 * field, no voucher code, no internal note, no staff name beyond the specialist's first name (docs/rules.md, Roles).
 */
class MyRequestDetailController extends Controller
{
    /**
     * The history a customer sees: action => [who for a customer's own action or a staff/system one, what, whether its note is theirs].
     * Anything not listed (BOS checks, a send-back between staff, code failures, email logs) is internal and never leaves.
     */
    private const EVENTS = [
        'filed' => ['You', 'We', 'filed this request', 'started this request for you', false],
        'fixed' => ['You', 'We', 'fixed this request and sent it again', 'fixed this request and sent it again', false],
        'confirmed' => ['You', 'You', 'checked and confirmed this request', 'checked and confirmed this request', false],
        'photo_asked' => ['Your account specialist', 'Your account specialist', 'asked you for a photo', 'asked you for a photo', false],
        'returned' => ['Your account specialist', 'Your account specialist', 'returned this for a fix', 'returned this for a fix', true],
        'endorsed' => ['Your account specialist', 'Your account specialist', 'checked this and sent it to Logistics', 'checked this and sent it to Logistics', false],
        'approved' => ['We', 'We', 'approved this', 'approved this', false],
        'code_created' => ['We', 'We', 'created your voucher', 'created your voucher', false],
        'code_used' => ['You', 'You', 'used your voucher', 'used your voucher', false],
        'rejected' => ['We', 'We', 'closed this request', 'closed this request', true],
        'covered' => ['We', 'We', 'closed this request, another one covers this delivery', 'closed this request, another one covers this delivery', false],
        'reopened' => ['We', 'We', 'reopened this request', 'reopened this request', false],
    ];

    /** Whose requests show: the customer's own, or another customer's in the tester's preview (read only; docs/rules.md, Customer preview). */
    private function whose(Request $request): int
    {
        return Preview::of($request->user())['id'] ?? $request->user()->id;
    }

    /** The customer's visible requests, alias `r`. */
    private function mine(Request $request): Builder
    {
        return DB::table('voucher_requests as r')
            ->where('r.customer_id', $this->whose($request))
            ->whereNull('r.deleted_at')
            ->where('r.source', '<>', 'import');
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $me = $this->whose($request);
        $preview = $me !== $request->user()->id;
        $near = 'from voucher_requests where customer_id = ? and deleted_at is null and source <> \'import\'';

        $r = $this->mine($request)
            ->leftJoin('users as s', 's.id', '=', 'r.account_specialist_id')
            ->leftJoin('vouchers as v', 'v.request_id', '=', 'r.id')
            ->where('r.id', $id)
            ->selectRaw(
                "r.id, r.ticket_no, r.stage, r.source, r.dr_no, r.shopify_order_name, r.dr_date, r.issue_type_id, r.pcs_claimed, r.notes, r.remarks,
                 r.amount_approved, r.account_specialist_id, r.created_at, r.endorsed_at, r.approved_by, r.approved_at, r.ra_confirmed_at,
                 exists (select 1 from request_events pa where pa.request_id = r.id and pa.action = 'photo_asked') as asked, s.name as specialist, v.used_order_name, v.used_at,
                 (select min(id) {$near} and id > r.id) as newer, (select max(id) {$near} and id < r.id) as older,
                 (select count(*) {$near} and id >= r.id) as pos, (select count(*) {$near}) as total",
                [$me, $me, $me, $me],
            )
            ->first();

        if (! $r) {
            return response()->json(['message' => 'That request was not found.'], 404);
        }

        $issue = IssueType::cached();
        $done = in_array($r->stage, ['approved', 'issued', 'used'], true);

        return response()->json(['request' => [
            'id' => $r->id,
            'ticket' => $r->ticket_no,
            'stage' => $r->stage,
            'status' => VoucherRequest::STAGE_LABELS[$r->stage],
            'source' => $r->source,
            'email' => $preview ? Preview::of($request->user())['email'] : $request->user()->email,
            'specialist' => $r->specialist ? explode(' ', trim($r->specialist))[0] : null,
            'dr' => $r->dr_no,
            'order' => $r->shopify_order_name,
            'delivered' => $r->dr_date,
            'issue' => array_column($issue, 'name', 'id')[$r->issue_type_id] ?? '',
            'issue_code' => array_column($issue, 'code', 'id')[$r->issue_type_id] ?? '',
            'pcs' => $r->pcs_claimed,
            'notes' => $r->notes, // what the customer wrote themselves
            // the note staff wrote for the customer: only a returned or closed request carries one (on `filed` it can be Logistics' note to the AS)
            'remarks' => in_array($r->stage, ['returned', 'rejected'], true) ? $r->remarks : null,
            'amount_approved' => $done && $r->amount_approved !== null ? bcadd((string) $r->amount_approved, '0', 2) : null,
            'used_order' => $r->stage === 'used' ? $r->used_order_name : null,
            'used_at' => $r->stage === 'used' && $r->used_at ? Carbon::parse($r->used_at)->toIso8601String() : null,
            // which egg labels fit: the system approved it alone, or an RA request the account specialist approved without Logistics
            'auto' => $done && $r->approved_by === null && $r->approved_at !== null,
            'skipped' => $done && $r->source === 'ra' && $r->endorsed_at === null && $r->approved_by !== null,
            // what the Fix form fills from (slice 33): the ids of the picked issue type and account specialist
            'issue_id' => $r->issue_type_id,
            'specialist_id' => $r->account_specialist_id,
            // never as the previewed customer
            'actions' => $preview ? [] : $this->actions($request->user(), $r),
            'filed_at' => $r->created_at ? Carbon::parse($r->created_at)->toIso8601String() : null,
        ], 'nav' => ['newer' => $r->newer, 'older' => $r->older, 'pos' => (int) $r->pos, 'total' => (int) $r->total]]);
    }

    /** What the customer may do on their own request now (the routes check it again). @return list<string> */
    private function actions(Customer $me, object $r): array
    {
        return array_keys(array_filter([
            'fix' => $r->stage === 'returned' && $r->source !== 'ra' && $me->hasPermission('requests.edit'),
            'confirm' => $r->stage === 'filed' && $r->source === 'ra' && $r->ra_confirmed_at === null && $me->hasPermission('requests.edit'),
            'photo' => $r->stage === 'filed' && $r->asked && $me->hasPermission('requests.add'), // the upload's own permission
        ]));
    }

    /** The events a customer may see, oldest first. A request that is not theirs gives an empty list (show says 404). */
    public function history(Request $request, int $id): JsonResponse
    {
        $events = $this->mine($request)
            ->join('request_events as e', 'e.request_id', '=', 'r.id')
            ->where('r.id', $id)
            ->whereIn('e.action', array_keys(self::EVENTS))
            ->orderBy('e.id')
            ->limit(200)
            ->get(['e.action', 'e.actor_type', 'e.note', 'e.created_at']);

        return response()->json(['events' => $events->map(function ($e) {
            [$own, $staff, $own_what, $staff_what, $note] = self::EVENTS[$e->action];
            $mine = $e->actor_type === 'customer';

            return [
                'action' => $e->action,
                'who' => $mine ? $own : $staff,
                'what' => $mine ? $own_what : $staff_what,
                'note' => $note ? $e->note : null,
                'at' => Carbon::parse($e->created_at)->toIso8601String(),
            ];
        })->values()]);
    }

    /** The uploaded files of this customer's request, in the same shape as the staff list. */
    public function photos(Request $request, int $id): JsonResponse
    {
        $rows = $this->mine($request)
            ->join('request_photos as p', 'p.request_id', '=', 'r.id')
            ->where('r.id', $id)
            ->where('p.source', 'upload')
            ->orderBy('p.id')
            ->get(['p.id', 'p.name', 'p.mime']);

        return response()->json(['photos' => $rows->map(fn ($p) => [
            'id' => $p->id,
            'name' => $p->name,
            'pdf' => $p->mime === 'application/pdf',
            'url' => "/api/my/photos/{$p->id}",
        ])->values()]);
    }

    public function photo(Request $request, int $id): JsonResponse|StreamedResponse
    {
        $p = $this->mine($request)
            ->join('request_photos as p', 'p.request_id', '=', 'r.id')
            ->where('p.id', $id)
            ->where('p.source', 'upload')
            ->first(['p.path', 'p.name', 'p.mime']);

        if (! $p || ! Storage::disk('local')->exists($p->path)) {
            return response()->json(['message' => 'That file was not found.'], 404);
        }

        // inline, and the browser must not guess another type from the bytes
        return Storage::disk('local')->response($p->path, $p->name, ['Content-Type' => $p->mime, 'X-Content-Type-Options' => 'nosniff']);
    }
}
