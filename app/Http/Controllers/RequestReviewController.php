<?php

namespace App\Http\Controllers;

use App\Models\RequestEvent;
use App\Models\ReturnReason;
use App\Models\User;
use App\Models\VoucherRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The review actions on a request (docs/rules.md, Requests): the account specialist endorses it to Logistics or
 * returns it to the customer; Logistics approves it with an amount or sends it back to the account specialist; an
 * admin rejects a request (before it is approved) or reopens a rejected one.
 *
 * POST /api/requests/{id}/review {action, from?, remarks?, amount?}: 3 queries (auth, one guarded update, the event). The update
 * names the stage the action starts from, who may see the request, and that the approver is not the endorser, so two
 * people clicking at once cannot both win. When it changes nothing, one read says why (404, 409 or 403): 3 queries as well.
 */
class RequestReviewController extends Controller
{
    /**
     * action => [permission, the stages it can start from, to stage, the event's action].
     * A request that is approved or later is never rejected: a voucher code may already exist.
     */
    public const ACTIONS = [
        'endorse' => ['requests.verify', ['filed'], 'endorsed', 'endorsed'],
        'return' => ['requests.verify', ['filed'], 'returned', 'returned'],
        'approve' => ['requests.approve', ['endorsed'], 'approved', 'approved'],
        'send_back' => ['requests.approve', ['endorsed'], 'filed', 'sent_back'],
        'reject' => ['requests.close', ['filed', 'returned', 'endorsed'], 'rejected', 'rejected'],
        'reopen' => ['requests.close', ['rejected'], 'filed', 'reopened'],
    ];

    public function store(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'action' => ['required', Rule::in(array_keys(self::ACTIONS))],
            'from' => ['nullable', 'string'],
            'remarks' => ['required_if:action,return,send_back,reject', 'nullable', 'string', 'max:1000'],
            'amount' => ['required_if:action,approve', 'nullable', 'decimal:0,2', 'gt:0', 'lt:10000000000'],
        ], [
            'remarks.required_if' => 'Write the reason.',
            'remarks.max' => 'Keep the remarks to 1000 characters or fewer.',
            'amount.required_if' => 'Enter the voucher amount.',
            'amount.decimal' => 'Enter the amount in pesos, with up to 2 decimals.',
            'amount.gt' => 'The amount must be more than 0.',
            'amount.lt' => 'That amount is too large.',
        ]);

        $action = $data['action'];
        [$permission, $froms, $to, $event] = self::ACTIONS[$action];
        abort_unless($user->hasPermission($permission), 403);

        // an action with several starting stages (reject) says which one the screen is looking at
        $from = $data['from'] ?? $froms[0];
        if (! in_array($from, $froms, true)) {
            return response()->json(['message' => 'That request cannot be moved from there.', 'errors' => ['from' => ['That request cannot be moved from there.']]], 422);
        }

        $remarks = isset($data['remarks']) ? trim($data['remarks']) : null;
        $changes = match ($action) {
            'endorse' => ['endorsed_by' => $user->id, 'endorsed_at' => now(), 'remarks' => null],
            'reopen' => ['remarks' => null],
            'approve' => ['approved_by' => $user->id, 'approved_at' => now(), 'amount_approved' => bcadd((string) $data['amount'], '0', 2), 'remarks' => null],
            default => ['remarks' => $remarks],
        };

        $moved = DB::transaction(function () use ($id, $user, $action, $from, $to, $event, $changes, $remarks) {
            $done = VoucherRequest::whereKey($id)
                ->where('stage', $from)
                ->when(! $user->hasPermission('requests.view_all'), fn ($q) => $q->where('account_specialist_id', $user->id))
                ->when($action === 'approve', fn ($q) => $q->where(fn ($q) => $q->whereNull('endorsed_by')->orWhere('endorsed_by', '!=', $user->id)))
                ->update(['stage' => $to, ...$changes]);

            if ($done) {
                RequestEvent::record($id, $event, 'staff', $user->id, $from, $to, $remarks, $action === 'approve' ? ['amount' => $changes['amount_approved']] : null);
            }

            return $done;
        });

        if (! $moved) {
            return $this->why($id, $user, $from);
        }

        return response()->json(['request' => [
            'id' => $id,
            'stage' => $to,
            'status' => VoucherRequest::STAGE_LABELS[$to],
            'amount_approved' => $changes['amount_approved'] ?? null,
            'remarks' => $changes['remarks'],
        ]]);
    }

    /** The active reasons the panel offers to fill the remarks (0 queries warm, 1 cold). */
    public function reasons(): JsonResponse
    {
        return response()->json(['reasons' => array_values(array_column(array_filter(ReturnReason::cached(), fn ($r) => $r['is_active']), 'name'))]);
    }

    /** Nothing changed: not visible or gone (404), no longer at that step (409), or the approver endorsed it (403). One read. */
    private function why(int $id, User $user, string $from): JsonResponse
    {
        $r = VoucherRequest::whereKey($id)
            ->when(! $user->hasPermission('requests.view_all'), fn ($q) => $q->where('account_specialist_id', $user->id))
            ->first(['stage', 'endorsed_by']);

        if (! $r) {
            return response()->json(['message' => 'That request was not found.'], 404);
        }
        if ($r->stage !== $from) {
            return response()->json(['message' => 'This request has already moved on. Reload to see where it is now.'], 409);
        }

        return response()->json(['message' => 'You endorsed this request, so someone else must approve it.'], 403);
    }
}
