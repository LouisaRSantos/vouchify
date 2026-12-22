<?php

namespace App\Http\Controllers;

use App\Models\VoucherRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/pulse: a stamp of the requests this person can see (how many, and the latest change). The screens poll it
 * every 30 seconds and read their own data again only when the stamp moves (docs/optimization.md, Polling).
 * 2 queries: auth, and one aggregate scoped like the list (requests.view_own: only their own requests).
 * It carries no ids or names, only the stamp.
 */
class PulseController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        $row = DB::table('voucher_requests')
            ->whereNull('deleted_at')
            ->when(! $user->hasPermission('requests.view_all'), fn ($q) => $q->where(VoucherRequest::mine($user->id)))
            ->selectRaw('count(*) as n, max(updated_at) as t')
            ->first();

        return response()->json(['stamp' => "{$row->n}:{$row->t}"]);
    }
}
