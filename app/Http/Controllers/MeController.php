<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\VoucherRequest;
use App\Support\Notifications;
use App\Support\Preview;
use App\Support\SettingRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * GET /api/me: who is signed in and which pages they can open. The staff shell reads it to draw the nav.
 * Queries: 1 (auth) when the role cache is warm, 2 when cold; +1 for the Home badge of someone who can act and has no Dashboard
 * (slice 25), so at most 3. Pages come from config/pages.php and the
 * role's cached permissions, so this never looks at a role name.
 */
class MeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        // a customer (slices 30a, 31a): their own pages, no Find, the bell when the Customer role may see requests (slice 35, no query); 1 query (auth)
        $pages = [];
        foreach (config($user instanceof Customer ? 'pages.customer' : 'pages.pages') as $page) {
            if (! Route::has($page['route'])) {
                continue; // not built yet
            }
            if ($page['permission'] && ! collect($page['permission'])->contains(fn ($code) => $user->hasPermission($code))) {
                continue;
            }

            $label = isset($page['alt']) && $user->hasPermission($page['alt'][0]) ? $page['alt'][1] : $page['label'];
            $icon = $page['key'] === 'home' && isset($page['alt']) && $user->hasPermission($page['alt'][0]) ? 'dash' : $page['key'];
            $pages[] = ['key' => $page['key'], 'label' => $label, 'group' => $page['group'], 'icon' => $icon, 'url' => route($page['route'], [], false)];
        }

        if ($user instanceof Customer) {
            // `file` (slice 33): the File page, for the phone egg and the File buttons; null when the Customer role may not file
            $file = Route::has('my.file') && $user->hasPermission('requests.add') ? route('my.file', [], false) : null;

            // the customer preview switch, only for the tester account while an admin has it on (docs/rules.md, Customer preview; no query)
            $shown = Preview::of($user);
            $preview = Preview::allowed($user) ? ['on' => $shown !== null, 'name' => $shown['name'] ?? null, 'email' => SettingRules::all()['preview_customer']] : null;

            return response()->json(['name' => $user->name, 'email' => $user->email, 'role' => 'Customer', 'pages' => $pages, 'find' => false, 'file' => $file, 'bell' => Notifications::enabled($user), 'counts' => (object) [], 'preview' => $preview, 'tour' => WalkthroughController::state($user)]);
        }

        $counts = [];
        if (! $user->hasPermission('dashboard.view') && $user->hasPermission('requests.view') && Route::has('requests.index')) {
            $waiting = VoucherRequest::needingQuery($user); // null when this person can neither endorse nor approve
            if ($waiting) {
                $counts['home'] = $waiting->count(); // 1 query
            }
        }

        return response()->json([
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->roleName(),
            'pages' => $pages,
            // the phone bar's egg: Find, once there is a request list to search
            'find' => Route::has('requests.index') && $user->can('requests.view'),
            // the bell (slice 27a): shown only to someone with a notification list (App\Support\Notifications::kinds); no query
            'bell' => Notifications::enabled($user),
            // badge numbers by page key. `home` (slice 25) is what waits for this person, on the phone's Home tab; the admin's
            // Home is the Dashboard, which has its own bar, so the admin gets none and this costs no query for them
            'counts' => (object) $counts,
            'tour' => WalkthroughController::state($user), // the Guide: seen, language, the steps this person may see; no query
        ]);
    }
}
