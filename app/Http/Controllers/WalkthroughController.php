<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The Guide (docs/design.md, Guide), for staff and customers. GET /api/me carries `state()`; POST /api/walkthrough saves that this
 * account has seen it, or the language it picked, on the person's own row only. Queries: 2 (auth, one update). Not logged, like the
 * bell's read marker.
 */
class WalkthroughController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate(['seen' => ['sometimes', 'accepted'], 'lang' => ['sometimes', 'in:en,tl']]);
        $set = array_filter([
            'walkthrough_seen_at' => isset($data['seen']) ? now() : null,
            'walkthrough_lang' => $data['lang'] ?? null,
        ]);
        if ($set) {
            DB::table($request->user()->getTable())->where('id', $request->user()->id)->update($set);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * The columns ride on the signed-in row and the permissions on the role cache, so this adds no query.
     *
     * @return array{seen: bool, lang: string, steps: list<string>}
     */
    public static function state(User|Customer $user): array
    {
        return [
            'seen' => $user->walkthrough_seen_at !== null,
            'lang' => $user->walkthrough_lang ?? 'en',
            'steps' => self::steps($user),
        ];
    }

    /**
     * Only what this person's permissions allow, never by role name. The words for each step are in resources/js/guide-steps.js.
     *
     * @return list<string>
     */
    private static function steps(User|Customer $user): array
    {
        if ($user instanceof Customer) {
            [$add, $view, $vouchers] = [$user->hasPermission('requests.add'), $user->hasPermission('requests.view'), $user->hasPermission('vouchers.view')];
            $may = ['file' => $add, 'proof' => $add, 'track' => $view, 'egg' => $vouchers, 'code' => $vouchers];
        } else {
            $view = $user->hasPermission('requests.view');
            $endorse = $view && $user->hasPermission('requests.endorse');
            $approve = $view && $user->hasPermission('requests.approve');
            // approving an RA request takes both (docs/rules.md, Requests); approving without endorsing is Logistics' check of a claim
            $check = $approve && ! $endorse;
            $may = [
                'needs' => $endorse || $approve, 'verify' => $endorse, 'endorse' => $endorse, 'return' => $endorse, 'ra' => $endorse && $approve,
                'dr' => $check, 'amount' => $check, 'approve' => $check, 'sendback' => $check,
            ];
        }
        $steps = array_keys(array_filter($may));

        return $steps ? [...$steps, 'guide'] : [];
    }
}
