<?php

namespace App\Http\Controllers;

use App\Models\IssueType;
use App\Models\RequestLine;
use App\Models\User;
use App\Models\VoucherRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One request in full, for the request screen (docs/design.md).
 * Queries: show 3 (auth, the request joined with customer and specialist, its BOS lines); history 3 (auth, the
 * position and visibility, the events). An id the person may not see answers 404 after 2, and never says whether it exists.
 * Who sees what: requests.view_all every request, requests.view_own only those assigned to the signed-in user.
 */
class RequestDetailController extends Controller
{
    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        $r = DB::table('voucher_requests as r')
            ->join('customers as c', 'c.id', '=', 'r.customer_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.account_specialist_id')
            ->where('r.id', $id)
            ->whereNull('r.deleted_at')
            ->when(! $user->hasPermission('requests.view_all'), fn ($q) => $q->where('r.account_specialist_id', $user->id))
            ->first([
                'r.id', 'r.ticket_no', 'r.stage', 'r.source', 'r.dr_no', 'r.shopify_order_name', 'r.dr_date', 'r.issue_type_id',
                'r.pcs_claimed', 'r.pcs_erp', 'r.amount_computed', 'r.amount_approved', 'r.auto_validated', 'r.erp_status', 'r.erp_checked_at',
                'r.bos_received_date', 'r.bos_cust_no', 'r.endorsed_by', 'r.account_specialist_id', 'r.remarks', 'r.notes', 'r.created_at',
                'c.name as customer', 'c.email as customer_email', 'u.name as specialist',
            ]);

        if (! $r) {
            return $this->notFound();
        }

        $lines = RequestLine::where('request_id', $id)->orderBy('id')->get(['item_code', 'item_desc', 'pcs', 'amount']);
        $issue = IssueType::cached();

        return response()->json(['request' => [
            'id' => $r->id,
            'ticket' => $r->ticket_no,
            'stage' => $r->stage,
            'status' => VoucherRequest::STAGE_LABELS[$r->stage],
            'source' => $r->source,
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
            // What this person may do now (the guarded update in RequestReviewController checks it again)
            'actions' => $this->actions($user, $r),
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
        $own = ! $user->hasPermission('requests.view_all');
        $scope = ' and deleted_at is null'.($own ? ' and account_specialist_id = ?' : '');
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
        $actions = array_values(array_filter(
            array_keys(RequestReviewController::ACTIONS),
            fn (string $a) => in_array($r->stage, RequestReviewController::ACTIONS[$a][1], true)
                && $user->hasPermission(RequestReviewController::ACTIONS[$a][0])
                && ($a !== 'approve' || $r->endorsed_by !== $user->id),
        ));

        // fixing a returned request is a page of its own (the filing form), not a review action
        if ($r->stage === 'returned' && $user->hasPermission('requests.file')) {
            $actions[] = 'fix';
        }

        return $actions;
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'That request was not found.'], 404);
    }
}
