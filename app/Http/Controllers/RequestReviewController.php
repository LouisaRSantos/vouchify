<?php

namespace App\Http\Controllers;

use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\ReturnReason;
use App\Models\User;
use App\Models\VoucherRequest;
use App\Support\Peso;
use App\Support\SettingRules;
use App\Support\SheetWriter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The review actions on a request (docs/rules.md, Requests): the account specialist endorses it to Logistics or
 * returns it to the customer (a duplicate DR or a wrong attachment, nothing else); Logistics approves it with an amount,
 * sends it back to the account specialist or disapproves it; an admin rejects a request (before its voucher exists) or
 * reopens a rejected one.
 *
 * POST /api/requests/{id}/review {action, from?, reason?, remarks?, amount?}: 3 queries (auth, one guarded update, the event). The update
 * names the stage the action starts from, who may see the request, and that the approver is not the endorser, so two
 * people clicking at once cannot both win. When it changes nothing, one read says why (404, 409 or 403): 3 queries as well.
 * Approve also needs the delivery to have no other request's voucher (QA-05), by the voucher's DR or its code (a customer claim's
 * `customer_dr` is its delivery's code, VoucherCode::key); the refusal names the ticket holding it. Two approvals in the same minute,
 * before either voucher exists, are settled by CreateShopifyVoucher: the one that does not get the voucher is covered.
 * Endorsing makes the claim hold its delivery (QA-07): when another request holds it, 409 with that ticket, 3 queries.
 * An approved request is rejected only while its voucher is `failed` (QA-18): the job sets it pending before it asks Shopify, so a code
 * is never made for a rejected request. The failed voucher goes after the response, and the delivery is free again.
 */
class RequestReviewController extends Controller
{
    /** The stages where a request still waits for a decision. */
    public const OPEN = ['filed', 'returned', 'endorsed'];

    /** action => [permission, the stages it can start from, to stage, the event's action]. */
    public const ACTIONS = [
        'endorse' => ['requests.endorse', ['filed'], 'endorsed', 'endorsed'],
        'return' => ['requests.endorse', ['filed'], 'returned', 'returned'],
        // an RA request skips Logistics: its account specialist or an admin approves it from `filed` (and never endorses it), so that also
        // needs `requests.endorse`, which Logistics does not have (QA-12)
        'approve' => ['requests.approve', ['endorsed', 'filed'], 'approved', 'approved'],
        'send_back' => ['requests.approve', ['endorsed'], 'filed', 'sent_back'],
        'reject' => ['requests.close', ['filed', 'returned', 'endorsed', 'approved'], 'rejected', 'rejected'],
        'reopen' => ['requests.close', ['rejected'], 'filed', 'reopened'],
    ];

    /** The only reasons a claim is returned to the customer for, in the old app's words (docs/rules.md, Review actions). */
    public const RETURN_REASONS = ['duplicate' => SheetWriter::DUPLICATE, 'attachment' => 'Incorrect Attachments'];

    public const NOT_LOGISTICS = 'Only Logistics decides an endorsed claim.';

    /** What the account specialist may correct on a claim still waiting for them (docs/rules.md, Review actions). */
    private const EDITABLE = ['issue_type_id', 'order_reference', 'dr_date', 'pcs_claimed'];

    /** The customer never filed an RA request, so it is never sent to them to fix, and nobody rewrites it (QA-06). */
    public const RA_NOT_RETURNED = 'An RA request is not returned to the customer. Approve it, or ask an admin to reject it.';

    public const RA_NOT_YOURS = 'An RA request is approved by its account specialist or an admin.';

    /**
     * A request from the old sheet (the Google Form) is view only while the sheet switches are off (QA-09). While they are on
     * (SettingRules::sheetOpen) it is reviewed here like any other, and each action marks it to be written back (docs/pilot.md).
     * It is never fixed or added to here; only its voucher email is resent.
     */
    public const IMPORT_VIEW_ONLY = 'This request came from the old sheet, so it is view only here.';

    /** A voucher `vx` of another request for this request's delivery. The update reads only `vouchers` (MySQL refuses its own table there). */
    private const OTHER_VOUCHER = 'vx.request_id <> voucher_requests.id and (vx.dr_no = voucher_requests.dr_no or vx.code = voucher_requests.customer_dr)';

    /**
     * SQL: the most a voucher of this request usually is (QA-13): twice what BOS says; with no BOS amount, the pieces at the highest price
     * per piece (`bos_max_price_per_pc`, bound here). Above it the person is asked first (`confirmed`): a DR number was typed as the amount before.
     */
    private const USUAL = 'case when amount_computed > 0 then 2 * amount_computed else cast(? as decimal(14, 2)) * pcs_claimed end';

    public function store(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'action' => ['required', Rule::in(array_keys(self::ACTIONS))],
            'from' => ['nullable', 'string'],
            'reason' => ['required_if:action,return', 'nullable', Rule::in(array_keys(self::RETURN_REASONS))],
            'remarks' => ['required_if:action,send_back,reject', 'nullable', 'string', 'max:1000'],
            'amount' => ['required_if:action,approve', 'nullable', 'decimal:0,2', 'gt:0', 'lt:10000000000'],
            'confirmed' => 'boolean',
        ], [
            'remarks.required_if' => 'Write the reason.',
            'reason.required_if' => 'Pick why it is returned.',
            'reason.in' => 'Pick why it is returned.',
            'remarks.max' => 'Keep the remarks to 1000 characters or fewer.',
            'amount.required_if' => 'Enter the voucher amount.',
            'amount.decimal' => 'Enter the amount in pesos, with up to 2 decimals.',
            'amount.gt' => 'The amount must be more than 0.',
            'amount.lt' => 'That amount is too large.',
        ]);

        $action = $data['action'];
        [$permission, $froms, $to, $event] = self::ACTIONS[$action];
        // an action with several starting stages (reject) says which one the screen is looking at
        $from = $data['from'] ?? $froms[0];
        // disapproving an endorsed claim is Logistics' own; every other reject needs `requests.close`
        abort_unless($user->hasPermission($permission) || ($action === 'reject' && $from === 'endorsed' && $user->approvesClaims()), 403);
        abort_if(in_array($action, ['approve', 'send_back'], true) && $from === 'endorsed' && ! $user->approvesClaims(), 403, self::NOT_LOGISTICS);
        if (! in_array($from, $froms, true)) {
            return response()->json(['message' => 'That request cannot be moved from there.', 'errors' => ['from' => ['That request cannot be moved from there.']]], 422);
        }

        $amount = $action === 'approve' ? bcadd((string) $data['amount'], '0', 2) : null;
        $asked = $action === 'approve' && ! ($data['confirmed'] ?? false);
        if ($amount !== null) {
            if (! SettingRules::warm()) { // the limit is money: never guessed, and a 4th query is over the budget
                return response()->json(['message' => 'Reload the page and try again.'], 409);
            }
            $most = SettingRules::all()['max_voucher_amount'];
            if (bccomp($amount, $most, 2) > 0) {
                return response()->json(['message' => 'The most a voucher can be is '.Peso::show($most).'. Ask an admin.'], 422);
            }
        }

        $remarks = isset($data['remarks']) ? trim($data['remarks']) : null;
        if ($action === 'return') { // the reason, then the note when there is one
            $remarks = self::RETURN_REASONS[$data['reason']].($remarks ? ": {$remarks}" : '');
        }
        $changes = match ($action) {
            // the specialist confirms the delivery is this customer's, so the claim holds it from here (QA-07); the unique index lets one through
            'endorse' => ['endorsed_by' => $user->id, 'endorsed_at' => now(), 'remarks' => null, 'customer_dr' => DB::raw('coalesce(customer_dr, dr_key)')],
            // a rejected claim lets go of its delivery: another customer may file it, this one still cannot (`dr_key`). It no longer counts as
            // approved either: the Dashboard adds up what has an approval date
            'reject' => ['remarks' => $remarks, 'customer_dr' => null, 'approved_by' => null, 'approved_at' => null, 'amount_approved' => null],
            'reopen' => ['remarks' => null],
            'approve' => ['approved_by' => $user->id, 'approved_at' => now(), 'amount_approved' => $amount, 'remarks' => null],
            default => ['remarks' => $remarks],
        };
        $changes['sheet_state'] = DB::raw("case when source = 'import' then 'due' else sheet_state end"); // to be written back

        $open = SettingRules::sheetOpen();
        try {
            $moved = DB::transaction(function () use ($id, $user, $action, $from, $to, $event, $changes, $remarks, $amount, $asked, $open) {
                $done = VoucherRequest::whereKey($id)
                    ->where('stage', $from)
                    ->when(! $open, fn ($q) => $q->where('source', '!=', 'import')) // view only (QA-09)
                    ->when(! $user->hasPermission('requests.every'), fn ($q) => $q->where(VoucherRequest::mine($user->id)))
                    ->when(in_array($action, ['endorse', 'return'], true), fn ($q) => $q->where('source', '!=', 'ra'))
                    ->when($action === 'approve' && $from === 'filed', fn ($q) => $q->whereRaw($user->hasPermission('requests.endorse') ? "source = 'ra'" : '0 = 1'))
                    ->when($from === 'approved', fn ($q) => $q->whereExists(fn ($q) => $q->from('vouchers as v')->whereColumn('v.request_id', 'voucher_requests.id')->where('v.status', 'failed')))
                    ->when($action === 'approve', fn ($q) => $q->where(fn ($q) => $q->whereNull('endorsed_by')->orWhere('endorsed_by', '!=', $user->id))
                        ->whereRaw('not exists (select 1 from vouchers vx where '.self::OTHER_VOUCHER.')'))
                    ->when($asked, fn ($q) => $q->whereRaw('cast(? as decimal(14, 2)) <= '.self::USUAL, [$amount, SettingRules::all()['bos_max_price_per_pc']]))
                    ->update(['stage' => $to, ...$changes]);

                if ($done) {
                    RequestEvent::record($id, $event, 'staff', $user->id, $from, $to,
                        $action === 'approve' && ! $asked ? 'Asked about this amount, and confirmed it.' : $remarks, $amount !== null ? ['amount' => $amount] : null);
                }

                return $done;
            });
        } catch (UniqueConstraintViolationException) {
            $holder = DB::table('voucher_requests as r')->join('voucher_requests as h', 'h.customer_dr', '=', 'r.dr_key')->where('r.id', $id)->value('h.ticket_no');

            return response()->json(['message' => "Another request already claims this delivery: {$holder}. Return this one, or ask an admin to reject the other."], 409);
        }

        if (! $moved) {
            return $this->why($id, $user, $from, $action, $amount);
        }
        if ($from === 'approved') { // rejected with a failed voucher: without it the delivery can get one again
            defer(fn () => DB::table('vouchers')->where('request_id', $id)->where('status', 'failed')->delete());
        }

        return response()->json(['request' => [
            'id' => $id,
            'stage' => $to,
            'status' => VoucherRequest::STAGE_LABELS[$to],
            'amount_approved' => $changes['amount_approved'] ?? null,
            'remarks' => $changes['remarks'],
        ]]);
    }

    /**
     * POST /api/requests/{id}/edit {issue_type_id, order_reference, dr_date, pcs_claimed}: the account specialist corrects a filed claim; never
     * its DR or ticket number. BOS is asked again, and the system never approves an edited claim: a count changed to match BOS would skip
     * Logistics (CheckDrInErp reads the `edited` event). A Google Form one has its new values written back to its sheet row.
     * 3 queries (auth, one guarded update, the event); refused: 2 (409).
     */
    public function edit(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasPermission('requests.endorse'), 403);
        $types = array_column(IssueType::cached(), null, 'id');
        $data = $request->validate(array_intersect_key(RequestController::rules($types), array_flip(self::EDITABLE)), RequestController::MESSAGES);
        $order = strtoupper($data['order_reference']);
        $open = SettingRules::sheetOpen();

        $done = DB::transaction(function () use ($id, $user, $data, $order, $types, $open) {
            $done = VoucherRequest::whereKey($id)
                ->where('stage', 'filed')
                ->where('source', '!=', 'ra')
                ->when(! $open, fn ($q) => $q->where('source', '!=', 'import')) // view only (QA-09)
                ->when(! $user->hasPermission('requests.every'), fn ($q) => $q->where(VoucherRequest::mine($user->id)))
                ->update([
                    'issue_type_id' => $data['issue_type_id'], 'shopify_order_name' => $order, 'dr_date' => $data['dr_date'], 'pcs_claimed' => $data['pcs_claimed'],
                    'erp_status' => 'pending', 'pcs_erp' => null, 'amount_computed' => '0.00', 'auto_validated' => false,
                    'sheet_state' => DB::raw("case when source = 'import' then 'due' else sheet_state end"),
                    'sheet_edited' => DB::raw("case when source = 'import' then 1 else sheet_edited end"),
                ]);

            if ($done) {
                RequestEvent::record($id, 'edited', 'staff', $user->id, null, null,
                    "Now {$data['pcs_claimed']} pcs, {$types[$data['issue_type_id']]['name']}, order {$order}, delivered {$data['dr_date']}.");
            }

            return $done;
        });

        if (! $done) {
            return response()->json(['message' => 'This request cannot be edited any more. Reload to see where it is now.'], 409);
        }

        return response()->json(['request' => ['id' => $id]]);
    }

    /**
     * POST /api/requests/{id}/ask-photo: the account specialist asks the customer of an RA request still To verify for a photo; they are
     * mailed and told in the bell. Once a day. 2 queries (auth, one guarded INSERT of the event); refused: 2 (409).
     */
    public function askPhoto(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasPermission('requests.endorse'), 403);

        $asked = DB::table('request_events')->insertUsing(
            ['request_id', 'actor_type', 'actor_id', 'action', 'created_at'],
            VoucherRequest::whereKey($id)
                ->where('source', 'ra')->where('stage', 'filed')
                ->when(! $user->hasPermission('requests.every'), fn ($q) => $q->where(VoucherRequest::mine($user->id)))
                ->whereNotExists(fn ($q) => $q->from('request_events as x')->whereColumn('x.request_id', 'voucher_requests.id')
                    ->where('x.action', 'photo_asked')->where('x.created_at', '>', now()->subDay()))
                ->selectRaw("id, 'staff', ?, 'photo_asked', ?", [$user->id, now()->toDateTimeString()]),
        );

        if (! $asked) {
            return response()->json(['message' => 'A photo was already asked for today, or the request is not waiting any more. Reload to see.'], 409);
        }

        return response()->json(['asked' => true]);
    }

    /**
     * POST /api/requests/{id}/cover {other}: keep this request and close `other` as "covered by" it (slice 10b). Both are on the
     * same DR, one is an RA request and one a customer claim. Only an open request (filed, returned, endorsed) is closed, and a
     * covered or rejected one is never the keeper. 3 queries (auth, one guarded update, the event); refused: 2 (409).
     */
    public function cover(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasPermission('requests.endorse'), 403);
        $other = (int) $request->validate(['other' => 'required|integer|min:1'])['other'];

        $done = DB::transaction(function () use ($id, $other, $user) {
            $done = VoucherRequest::whereKey($other)
                ->whereIn('stage', self::OPEN)
                ->when(! $user->hasPermission('requests.every'), fn ($q) => $q->where(VoucherRequest::mine($user->id)))
                ->whereExists(fn ($q) => $q->from('voucher_requests as k')
                    ->where('k.id', $id)->whereColumn('k.dr_no', 'voucher_requests.dr_no')->whereNull('k.deleted_at')
                    ->whereNotIn('k.stage', ['rejected', 'covered'])
                    ->whereIn('k.source', ['ra', 'customer'])->whereColumn('k.source', '!=', 'voucher_requests.source'))
                ->whereIn('source', ['ra', 'customer'])
                ->update(['stage' => 'covered', 'covered_by_id' => $id, 'remarks' => null]);

            if ($done) {
                RequestEvent::record($other, 'covered', 'staff', $user->id, null, 'covered', null, ['covered_by' => $id]);
            }

            return $done;
        });

        if (! $done) {
            return response()->json(['message' => 'That request cannot be covered. Reload to see where things stand.'], 409);
        }

        return response()->json(['request' => ['id' => $other, 'stage' => 'covered', 'covered_by' => $id]]);
    }

    /** The active reasons the panel offers to fill the remarks (0 queries warm, 1 cold). */
    public function reasons(): JsonResponse
    {
        return response()->json(['reasons' => array_values(array_column(array_filter(ReturnReason::cached(), fn ($r) => $r['is_active']), 'name'))]);
    }

    /**
     * Nothing changed: not visible or gone (404), an imported request while view only, or no longer at that step (409), an RA request returned (422) or approved by
     * Logistics (403), the approver endorsed it (403), its delivery already has another request's voucher (409), or the amount is unusual and must be confirmed (422 with
     * `confirm`: the same call with `confirmed` goes through). One read.
     */
    private function why(int $id, User $user, string $from, string $action, ?string $amount = null): JsonResponse
    {
        $r = VoucherRequest::whereKey($id)
            ->when(! $user->hasPermission('requests.every'), fn ($q) => $q->where(VoucherRequest::mine($user->id)))
            ->select('stage', 'endorsed_by', 'source', 'amount_computed', 'pcs_claimed')
            ->when($action === 'approve', fn ($q) => $q->selectRaw('(select h.ticket_no from vouchers vx join voucher_requests h on h.id = vx.request_id
                where '.self::OTHER_VOUCHER.' limit 1) as holder')->selectRaw(self::USUAL.' as usual', [SettingRules::all()['bos_max_price_per_pc']]))
            ->first();

        if (! $r) {
            return response()->json(['message' => 'That request was not found.'], 404);
        }
        if ($r->source === 'import' && ! SettingRules::sheetOpen()) {
            return response()->json(['message' => self::IMPORT_VIEW_ONLY], 409);
        }
        if ($r->stage !== $from) {
            return response()->json(['message' => 'This request has already moved on. Reload to see where it is now.'], 409);
        }
        if ($action === 'reject') { // it is still approved, so its voucher is not a failed one
            return response()->json(['message' => 'Its voucher is being made right now, so it cannot be rejected. Reload in a minute.'], 409);
        }
        if ($action === 'return' && $r->source === 'ra') {
            return response()->json(['message' => self::RA_NOT_RETURNED], 422);
        }
        if ($action === 'approve' && $from === 'filed' && $r->source === 'ra' && ! $user->hasPermission('requests.endorse')) {
            return response()->json(['message' => self::RA_NOT_YOURS], 403);
        }

        if ($r->endorsed_by === $user->id) {
            return response()->json(['message' => 'You endorsed this request, so someone else must approve it.'], 403);
        }
        if ($r->holder ?? null) {
            return response()->json(['message' => "This delivery already has a voucher, on {$r->holder}."], 409);
        }

        if ($amount !== null && ($from !== 'filed' || $r->source === 'ra') && bccomp($amount, (string) $r->usual, 2) > 0) {
            $why = bccomp((string) $r->amount_computed, '0', 2) > 0
                ? 'BOS says '.Peso::show($r->amount_computed).' and you typed '.Peso::show($amount).'.'
                : 'BOS has no amount for this delivery, and '.Peso::show($amount).' is a lot for '.$r->pcs_claimed.($r->pcs_claimed === 1 ? ' pc.' : ' pcs.');

            return response()->json(['message' => $why.' Approve it anyway?', 'confirm' => true], 422);
        }

        return response()->json(['message' => $r->source === 'ra'
            ? 'An RA request goes to its account specialist, not to Logistics.'
            : 'This request has to be endorsed to Logistics before it can be approved.'], 422);
    }
}
