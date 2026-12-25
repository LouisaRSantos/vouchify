<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Support\SettingRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/vouchers/{id}/check (`vouchers.check`, admins): "Needs a look" on Vouchers. Marks a flagged voucher as looked at: who and when, kept on the
 * voucher. The voucher itself is not touched (no Shopify call): it stays Ready and usable, it only stops counting under Needs a look.
 *
 * 2 queries (auth, one guarded UPDATE). It only writes for a Ready voucher that is at or above the flag amount and not marked yet, so a second
 * click, or a click after the limit was raised, changes nothing and says so. The audit line is written after the response.
 */
class VoucherCheckController extends Controller
{
    public function store(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $from = bcadd((string) SettingRules::cached('voucher_flag_amount'), '0', 2);

        $changed = DB::table('vouchers')
            ->where('id', $id)
            ->where('status', 'active')
            ->whereNull('looked_at')
            ->where('amount', '>=', $from)
            ->update(['looked_by' => $user->id, 'looked_at' => now(), 'updated_at' => now()]);

        if (! $changed) {
            return response()->json(['message' => 'That voucher is not waiting for a look any more. Reload the list.'], 409);
        }

        $ip = $request->ip();
        defer(fn () => ActivityLog::record('voucher.checked', 'user', $user->id, null, ['voucher' => $id], $ip));

        return response()->json(['ok' => true, 'by' => $user->name, 'at' => now()->toIso8601String()]);
    }
}
