<?php

namespace App\Http\Controllers;

use App\Models\IssueType;
use App\Models\RequestLine;
use App\Models\User;
use App\Models\VoucherRequest;
use App\Support\SettingRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One request in full, for the request screen (docs/design.md).
 * Queries: show 3 (auth, the request joined with customer and specialist, its BOS lines); history 3 (auth, the
 * position and visibility, the events). An id the person may not see answers 404 after 2, and never says whether it exists.
 * Who sees what: requests.every every request, requests.view only those assigned to the signed-in user.
 */
class RequestDetailController extends Controller
{
    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        $r = DB::table('voucher_requests as r')
            ->join('customers as c', 'c.id', '=', 'r.customer_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.account_specialist_id')
            ->leftJoin('voucher_requests as cb', 'cb.id', '=', 'r.covered_by_id')
            ->leftJoin('vouchers as v', 'v.request_id', '=', 'r.id')
            // the other request on this DR: an RA request and a customer claim are a pair (slice 10b)
            ->leftJoin('voucher_requests as o', 'o.id', '=', DB::raw("(select x.id from voucher_requests x where x.dr_no = r.dr_no and x.id <> r.id and x.deleted_at is null
                and x.stage not in ('rejected', 'covered') and x.source in ('ra', 'customer') and r.source in ('ra', 'customer') and x.source <> r.source order by x.id limit 1)"))
            // any other live request on this DR, when one of the two came from the Google Form (docs/pilot.md)
            ->leftJoin('voucher_requests as s', 's.id', '=', DB::raw(SettingRules::sheetOpen() ? "(select x.id from voucher_requests x where r.dr_no <> '' and x.id <> r.id
                and x.deleted_at is null and x.stage not in ('rejected', 'covered', 'returned') and (r.source = 'import' or x.source = 'import')
                and (x.dr_no = r.dr_no or x.sheet_code = r.dr_key or x.dr_key = r.sheet_code) order by x.id limit 1)" : 'null'))
            ->where('r.id', $id)
            ->whereNull('r.deleted_at')
            ->when(! $user->hasPermission('requests.every'), fn ($q) => $q->where(VoucherRequest::mine($user->id, 'r.')))
            ->first([
                'r.id', 'r.ticket_no', 'r.stage', 'r.source', 'r.dr_no', 'r.shopify_order_name', 'r.dr_date', 'r.issue_type_id',
                'r.pcs_claimed', 'r.pcs_erp', 'r.amount_computed', 'r.amount_approved', 'r.auto_validated', 'r.erp_status', 'r.erp_checked_at',
                'r.bos_received_date', 'r.bos_cust_no', 'r.bos_code_status', 'r.endorsed_by', 'r.account_specialist_id', 'r.remarks', 'r.notes', 'r.created_at',
                'c.name as customer', 'c.email as customer_email', 'u.name as specialist', 'cb.id as cover_id', 'cb.ticket_no as cover_ticket',
                // whose order BOS has this DR on: the customer's own (1), another's (0), or not known (null: no order has it yet, or the customer has no Shopify ID) (QA-07)
                DB::raw('(select max(ox.shopify_customer_id = c.shopify_customer_id) from order_drs dx join orders ox on ox.name = dx.shopify_order_name where dx.dr_no = r.dr_no) as on_own_order'),
                'r.customer_dr', 'v.status as voucher_status', 'v.error as voucher_error', 'v.code as voucher_code', 'o.id as other_id', 'o.ticket_no as other_ticket', 'o.stage as other_stage', 'o.pcs_claimed as other_pcs', 'o.source as other_source', DB::raw('o.customer_id <> r.customer_id as other_customer'), 's.id as same_id', 's.ticket_no as same_ticket',
            ]);

        if (! $r) {
            return $this->notFound();
        }

        $lines = RequestLine::where('request_id', $id)->orderBy('id')->get(['item_code', 'item_desc', 'pcs', 'amount']);
        $issue = IssueType::cached();
        $actions = $this->actions($user, $r);

        return response()->json(['request' => [
            'id' => $r->id,
            'ticket' => $r->ticket_no,
            'stage' => $r->stage,
            'status' => VoucherRequest::STAGE_LABELS[$r->stage],
            'source' => $r->source,
            'view_only' => $r->source === 'import' && ! SettingRules::sheetOpen(), // from the old sheet, and its switches are off
            'customer' => $r->customer,
            'email' => $r->customer_email,
            'specialist' => $r->specialist,
            'dr' => $r->dr_no,
            'order' => $r->shopify_order_name,
            'delivered' => $r->dr_date,
            'issue' => array_column($issue, 'name', 'id')[$r->issue_type_id] ?? '',
            'issue_id' => $r->issue_type_id,
            'specialist_id' => $r->account_specialist_id,
            'issue_code' => array_column($issue, 'code', 'id')[$r->issue_type_id] ?? '',
            'pcs' => $r->pcs_claimed,
            'notes' => $r->notes,
            'remarks' => $r->remarks,
            'covered_by' => $r->cover_id ? ['id' => $r->cover_id, 'ticket' => $r->cover_ticket] : null,
            // the paired request on the same DR, for the AS to compare (slice 10b)
            'other' => $r->other_id ? ['id' => $r->other_id, 'ticket' => $r->other_ticket, 'stage' => $r->other_stage, 'status' => VoucherRequest::STAGE_LABELS[$r->other_stage],
                'pcs' => $r->other_pcs, 'source' => $r->other_source, 'other_customer' => (bool) $r->other_customer] : null,
            'same_dr' => $r->same_id ? ['id' => $r->same_id, 'ticket' => $r->same_ticket] : null,
            // approved, but its voucher could not be made: why, and whether it is tried again (QA-18)
            'no_voucher' => $r->stage === 'approved' && $r->voucher_error !== null ? ['why' => $r->voucher_error, 'again' => $r->voucher_code !== null] : null,
            // What this person may do now (the guarded update in RequestReviewController checks it again)
            'actions' => $actions,
            'issue_options' => in_array('edit', $actions, true) ? RequestController::issueOptions() : [],
            'you_endorsed' => $r->stage === 'endorsed' && $r->endorsed_by === $user->id,
            'amount_approved' => $r->amount_approved === null ? null : bcadd((string) $r->amount_approved, '0', 2),
            'filed_at' => $r->created_at ? Carbon::parse($r->created_at)->toIso8601String() : null, // Asia/Manila, with its offset
            // The BOS check (staff screens only: customers never see BOS, docs/rules.md)
            'check' => [
                'status' => $r->erp_status, // pending, ok, no_match, no_data, price_check
                'auto_validated' => (bool) $r->auto_validated,
                'pcs_bos' => $r->pcs_erp,
                'amount' => bcadd((string) $r->amount_computed, '0', 2),
                'delivered' => $r->bos_received_date,
                'code' => $r->bos_cust_no,
                'code_status' => $r->bos_code_status, // confirmed, unconfirmed, unmapped, mismatch or null
                'owner' => $r->on_own_order === null ? 'unknown' : ($r->on_own_order ? 'own' : 'other'),
                'holds' => $r->customer_dr !== null, // this claim holds its delivery: nobody else can file it
                'checked_at' => $r->erp_checked_at ? Carbon::parse($r->erp_checked_at)->toIso8601String() : null,
                'lines' => $lines->map(fn ($l) => [
                    'item' => $l->item_desc ?? $l->item_code, 'code' => $l->item_code, 'pcs' => $l->pcs, 'amount' => $l->amount,
                ])->values(),
            ],
        ]]);
    }

    /** The events, oldest first, and where this request sits in the list (newest first) for Previous and Next. */
    public function history(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $own = ! $user->hasPermission('requests.every');
        $scope = ' and deleted_at is null'.($own ? " and (account_specialist_id = ? or (account_specialist_id is null and source = 'ra'))" : '');
        $who = $own ? [$user->id] : [];

        // One query: is it visible, the newer and older neighbours, "i of n". All on indexed columns.
        $nav = DB::selectOne(
            "select
                (select count(*) from voucher_requests where id = ?{$scope}) as visible,
                (select min(id) from voucher_requests where id > ?{$scope}) as newer,
                (select max(id) from voucher_requests where id < ?{$scope}) as older,
                (select count(*) from voucher_requests where id >= ?{$scope}) as pos,
                (select count(*) from voucher_requests where 1 = 1{$scope}) as total",
            [$id, ...$who, $id, ...$who, $id, ...$who, $id, ...$who, ...$who],
        );

        if (! $nav->visible) {
            return $this->notFound();
        }

        $events = DB::table('request_events as e')
            ->leftJoin('users as u', fn ($join) => $join->on('u.id', '=', 'e.actor_id')->where('e.actor_type', 'staff'))
            ->where('e.request_id', $id)
            ->orderBy('e.id')
            ->limit(200)
            ->get(['e.action', 'e.actor_type', 'e.note', 'e.from_stage', 'e.to_stage', 'e.created_at', 'u.name as who']);

        return response()->json([
            'events' => $events->map(fn ($e) => [
                'action' => $e->action,
                'who' => $e->who ?? ($e->actor_type === 'system' ? 'System' : 'Customer'),
                'by' => $e->actor_type,
                'note' => $e->note,
                'from' => $e->from_stage,
                'to' => $e->to_stage,
                'at' => Carbon::parse($e->created_at)->toIso8601String(),
            ])->values(),
            'nav' => ['newer' => $nav->newer, 'older' => $nav->older, 'pos' => (int) $nav->pos, 'total' => (int) $nav->total],
        ]);
    }

    /** @return list<string> */
    private function actions(User $user, object $r): array
    {
        $open = SettingRules::sheetOpen();
        $actions = array_values(array_filter(
            array_keys(RequestReviewController::ACTIONS),
            fn (string $a) => ($open || $r->source !== 'import') // view only (QA-09)
                && in_array($r->stage, RequestReviewController::ACTIONS[$a][1], true)
                && ($user->hasPermission(RequestReviewController::ACTIONS[$a][0]) || ($a === 'reject' && $r->stage === 'endorsed' && $user->approvesClaims()))
                && (! in_array($a, ['approve', 'send_back'], true) || $r->stage !== 'endorsed' || $user->approvesClaims())
                && ($a !== 'approve' || $r->endorsed_by !== $user->id)
                && (! in_array($a, ['endorse', 'return'], true) || $r->source !== 'ra')
                && ($a !== 'approve' || $r->stage !== 'filed' || ($r->source === 'ra' && $user->hasPermission('requests.endorse')))
                && ($a !== 'reject' || $r->stage !== 'approved' || $r->voucher_status === 'failed'),
        ));

        // keep this one and close the other on the same DR (slice 10b)
        if ($r->other_id && in_array($r->stage, ['filed', 'returned', 'endorsed', 'approved', 'issued', 'used'], true)
            && in_array($r->other_stage, RequestReviewController::OPEN, true) && $user->hasPermission('requests.endorse')) {
            $actions[] = 'cover';
        }

        // the customer of an RA request is asked for proof (pilot part 8)
        if ($r->stage === 'filed' && $r->source === 'ra' && $user->hasPermission('requests.endorse')) {
            $actions[] = 'ask_photo';
        }

        // correct what the claim says while it waits for the account specialist
        if ($r->stage === 'filed' && $r->source !== 'ra' && ($open || $r->source !== 'import') && $user->hasPermission('requests.endorse')) {
            $actions[] = 'edit';
        }

        // fixing a returned request is a page of its own (the filing form), not a review action
        if ($r->stage === 'returned' && ! in_array($r->source, ['ra', 'import'], true) && $user->hasPermission('requests.edit')) {
            $actions[] = 'fix';
        }

        // send the voucher email again (slice 18b): only while the code is live
        if ($r->stage === 'issued' && $r->voucher_status === 'active' && $user->hasPermission('vouchers.resend')) {
            $actions[] = 'resend';
        }

        return $actions;
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'That request was not found.'], 404);
    }
}
