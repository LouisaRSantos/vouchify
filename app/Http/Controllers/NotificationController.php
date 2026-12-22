<?php

namespace App\Http\Controllers;

use App\Support\Notifications;
use App\Support\SettingRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The bell (slice 27a). Every open screen reads GET /api/notifications on the Settings interval (`poll`, seconds).
 * List: 2 queries (auth, the events; the read marker is on the user row; the setting comes from the file cache, +1 cold).
 * Read: 2 queries (auth, one update). A person with no bell gets an empty list and costs no events query.
 */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([...Notifications::list($request->user()), 'poll' => SettingRules::all()['notifications_poll_seconds']]);
    }

    /** {all: true} marks everything read; {id} marks one. The id is only an event number in the person's own marker. */
    public function read(Request $request): JsonResponse
    {
        $data = $request->validate(['all' => ['sometimes', 'boolean'], 'id' => ['required_without:all', 'integer', 'min:1']]);

        Notifications::markRead($request->user(), ($data['all'] ?? false) ? null : (int) $data['id']);

        return response()->json(['ok' => true]);
    }
}
