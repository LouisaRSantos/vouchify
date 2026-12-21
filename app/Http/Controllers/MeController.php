<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * GET /api/me: who is signed in and which pages they can open. The staff shell reads it to draw the nav.
 * Queries: 1 (auth) when the role cache is warm, 2 when cold. Pages come from config/pages.php and the
 * role's cached permissions, so this never looks at a role name.
 */
class MeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        $pages = [];
        foreach (config('pages.pages') as $page) {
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

        return response()->json([
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->roleName(),
            'pages' => $pages,
            // the phone bar's egg: Find, once there is a request list to search
            'find' => Route::has('requests.index') && $user->can('requests.view'),
            // badge numbers by page key, e.g. ['requests' => 3]; nothing to count until those screens exist
            'counts' => (object) [],
        ]);
    }
}
