<?php

namespace App\Http\Controllers;

use App\Jobs\SendRequestEmails;
use App\Models\VoucherRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/requests/{id}/resend (`vouchers.resend`): send the customer their voucher email again. No mail goes out here:
 * the route writes one `email_resent` request event and SendRequestEmails mails it within a minute (docs/rules.md, Customer
 * emails). A new event is a new mail, so the once-per-event rule still holds. Imported requests are allowed (user's decision).
 *
 * 2 queries (auth, one guarded INSERT ... SELECT). The insert only happens for a request this person may see, that is `issued`
 * with an `active` voucher and has no earlier resend still waiting. When it writes nothing, one read says why: 3 queries.
 */
class RequestResendController extends Controller
{
    public function store(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $everyone = $user->hasPermission('requests.every');
        $now = now()->toDateTimeString();

        $waiting = fn ($q) => $q->from('request_events as e')
            ->leftJoin('request_emails as m', 'm.event_id', '=', 'e.id')
            ->whereColumn('e.request_id', 'r.id')
            ->where('e.action', 'email_resent')
            ->where('e.created_at', '>=', now()->subDays(SendRequestEmails::WINDOW_DAYS)->toDateTimeString())
            ->where(fn ($q) => $q->whereNull('m.id')->orWhere(fn ($q) => $q->whereNull('m.sent_at')->where('m.attempts', '<', SendRequestEmails::MAX_ATTEMPTS)))
            ->selectRaw('1');

        $written = DB::table('request_events')->insertUsing(
            ['request_id', 'actor_type', 'actor_id', 'action', 'created_at'],
            DB::table('voucher_requests as r')
                ->join('vouchers as v', 'v.request_id', '=', 'r.id')
                ->selectRaw("r.id, 'staff', ?, 'email_resent', ?", [$user->id, $now])
                ->where('r.id', $id)
                ->whereNull('r.deleted_at')
                ->where('r.stage', 'issued')
                ->where('v.status', 'active')
                ->when(! $everyone, fn ($q) => $q->where(VoucherRequest::mine($user->id, 'r.')))
                ->whereNotExists($waiting),
        );

        if ($written) {
            return response()->json(['ok' => true]);
        }

        $r = DB::table('voucher_requests as r')
            ->leftJoin('vouchers as v', 'v.request_id', '=', 'r.id')
            ->where('r.id', $id)
            ->whereNull('r.deleted_at')
            ->when(! $everyone, fn ($q) => $q->where(VoucherRequest::mine($user->id, 'r.')))
            ->first(['r.stage', 'v.status']);

        if (! $r) {
            return response()->json(['message' => 'That request was not found.'], 404);
        }

        return response()->json(['message' => $r->stage === 'used' || $r->status === 'used'
            ? 'The customer already used this voucher, so it is not sent again.'
            : ($r->stage === 'issued' && $r->status === 'active' ? 'An email is already on its way.' : 'This request has no active voucher to send.')], 409);
    }
}
