<?php

namespace App\Http\Controllers;

use App\Models\IssueType;
use App\Models\VoucherRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * GET /api/staff/home (requests.view): the "Up next" card of the staff Home (slice 25b), the oldest request that needs this person
 * (VoucherRequest::needsYou), scoped like the list. `next` is null when nothing waits, or when this person can neither endorse
 * nor approve. 2 queries (auth, one select joined to the customer with the first image proof as a subselect); 1 when they cannot act.
 */
class StaffHomeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $waiting = VoucherRequest::needingQuery($request->user());
        $r = $waiting
            ?->join('customers as c', 'c.id', '=', 'r.customer_id')
            ->orderBy('r.created_at')
            ->orderBy('r.id')
            ->selectRaw(
                'r.id, r.ticket_no, r.dr_no, r.stage, r.pcs_claimed, r.issue_type_id, r.created_at, r.erp_status, r.pcs_erp, c.name as customer, '
                // the first image the person uploaded (a PDF has no picture; GET /api/photos/{id} serves only uploads)
                ."(select min(p.id) from request_photos p where p.request_id = r.id and p.source = 'upload' and p.mime like 'image/%') as photo"
            )
            ->first();

        return response()->json(['next' => $r === null ? null : [
            'id' => $r->id,
            'ticket' => $r->ticket_no,
            'customer' => $r->customer,
            'pcs' => $r->pcs_claimed,
            'issue' => array_column(IssueType::cached(), 'name', 'id')[$r->issue_type_id] ?? '',
            'dr' => $r->dr_no,
            'stage' => $r->stage,
            'action' => $r->stage === 'filed' ? 'Verify' : 'Check DR for', // a filed one is verified, an endorsed one is checked by Logistics
            'photo' => $r->photo,
            'warning' => self::warning($r),
            'filed_at' => Carbon::parse($r->created_at)->toIso8601String(),
        ]]);
    }

    /** One line when BOS does not agree with the claim (the same facts as the BOS card), else null. Wording as `CheckDrInErp::note`. */
    private static function warning(object $r): ?string
    {
        return match ($r->erp_status) {
            'no_data' => 'BOS has no record of this DR yet.',
            'no_match' => $r->pcs_erp
                ? "BOS shows {$r->pcs_erp} pcs returned, the claim is {$r->pcs_claimed}."
                : "BOS shows no returns on this DR, the claim is {$r->pcs_claimed} pcs.",
            'price_check' => 'A price in BOS is over the limit.',
            default => null, // pending (not checked yet) or ok
        };
    }
}
