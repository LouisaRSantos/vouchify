<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Support\Preview;
use App\Support\SettingRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/my/preview {on: true|false} (docs/rules.md, Customer preview): the tester account switches the customer preview on or off.
 * Only the tester named in Settings, only while `preview_on` is on (else 403). On: finds the customer of `preview_customer` (must have a
 * Shopify ID, else 422) and keeps it in the session. 3 queries on (auth, the customer, the log), 2 off (auth, the log). A cold settings
 * cache answers 409 `reload` rather than spend a 4th query, as the Settings screen does.
 */
class MyPreviewController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (! SettingRules::warm()) {
            return response()->json(['message' => 'Reload the page and try again.', 'reload' => true], 409);
        }
        $me = $request->user();
        if (! Preview::allowed($me)) {
            return response()->json(['message' => 'The customer preview is not open to this account.'], 403);
        }

        if (! $request->boolean('on')) {
            $was = session(Preview::KEY);
            $request->session()->forget(Preview::KEY);
            ActivityLog::record('customer.preview_off', 'customer', $me->id, $me, ['customer' => $was['id'] ?? null], $request->ip());

            return response()->json(['on' => false]);
        }

        $email = SettingRules::all()['preview_customer'];
        $c = $email === '' ? null : DB::table('customers')->where('email', $email)->whereNotNull('shopify_customer_id')->first(['id', 'name', 'shopify_customer_id']);
        if (! $c || $c->id === $me->id) {
            return response()->json(['message' => 'Settings: that preview customer was not found.'], 422);
        }

        $request->session()->put(Preview::KEY, ['id' => $c->id, 'shopify' => $c->shopify_customer_id, 'name' => $c->name, 'email' => $email]);
        ActivityLog::record('customer.preview_on', 'customer', $me->id, $me, ['customer' => $c->id, 'email' => $email], $request->ip());

        return response()->json(['on' => true, 'name' => $c->name]);
    }
}
