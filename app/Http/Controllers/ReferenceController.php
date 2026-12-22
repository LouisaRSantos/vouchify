<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\IssueType;
use App\Models\ReturnReason;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The reference lists an admin edits: issue types and return reasons (`/api/{kind}`).
 * Queries (docs/optimization.md): list 0 data when warm, 1 cold. Create 2 (insert, log). Update 2 (update, log).
 * Writes read the cached list for their checks and the log's "before"; a cold cache answers 409 and the page
 * reloads the list, so a write never needs a third data query.
 */
class ReferenceController extends Controller
{
    /** kind => [model, log action prefix, label, may the last active one be turned off?, permission page] */
    private const KINDS = [
        'issue-types' => [IssueType::class, 'issue_type', 'issue type', false, 'issues'],
        'return-reasons' => [ReturnReason::class, 'return_reason', 'return reason', true, 'reasons'],
    ];

    private const MESSAGES = ['name.required' => 'Enter a name.', 'name.max' => 'Keep the name to 60 characters or fewer.'];

    public function index(Request $request, string $kind): JsonResponse
    {
        $this->allow($request, $kind, 'view');
        [$model] = self::KINDS[$kind];

        return response()->json(['items' => $model::cached()]);
    }

    public function store(Request $request, string $kind): JsonResponse
    {
        $this->allow($request, $kind, 'add');
        [$model, $log, $label] = self::KINDS[$kind];

        $rows = $model::cachedOrNull();
        if ($rows === null) {
            return $this->cold();
        }

        $name = $this->clean($request->validate(['name' => 'required|string|max:60'], self::MESSAGES)['name']);
        $code = rtrim(Str::limit(Str::slug($name, '_'), 30, ''), '_');
        $taken = $code === '' || collect($rows)->contains(fn ($r) => $r['code'] === $code || $this->same($r['name'], $name));
        if ($taken) {
            return $this->refuse("That {$label} is already on the list.");
        }

        try {
            $row = $model::create(['code' => $code, 'name' => $name, 'is_active' => true]);
        } catch (UniqueConstraintViolationException) {
            $model::forgetCached(); // someone else added it a moment ago

            return $this->refuse("That {$label} is already on the list.");
        }

        $item = ['id' => $row->id, 'code' => $code, 'name' => $name, 'is_active' => true];
        $model::putCached([...$rows, $item]);
        ActivityLog::record("{$log}.created", 'user', $request->user()->id, $row, ['after' => $item], $request->ip());

        return response()->json(['item' => $item], 201);
    }

    public function update(Request $request, string $kind, int $id): JsonResponse
    {
        $this->allow($request, $kind, 'edit');
        [$model, $log, $label, $mayEmpty] = self::KINDS[$kind];

        $rows = $model::cachedOrNull();
        if ($rows === null) {
            return $this->cold();
        }

        $at = array_search($id, array_column($rows, 'id'), true);
        if ($at === false) {
            abort(404);
        }
        $before = $rows[$at];

        $data = $request->validate(['name' => 'sometimes|required|string|max:60', 'is_active' => 'sometimes|boolean'], self::MESSAGES);
        if (isset($data['name'])) {
            $data['name'] = $this->clean($data['name']);
        }
        $changes = array_filter($data, fn ($v, $k) => $v !== $before[$k], ARRAY_FILTER_USE_BOTH);
        if (! $changes) {
            return response()->json(['item' => $before]);
        }

        foreach ($rows as $r) {
            if ($r['id'] !== $id && isset($changes['name']) && $this->same($r['name'], $changes['name'])) {
                return $this->refuse("That {$label} is already on the list.");
            }
        }
        $others = count(array_filter($rows, fn ($r) => $r['id'] !== $id && $r['is_active']));
        if (($changes['is_active'] ?? true) === false && ! $mayEmpty && $others === 0) {
            return $this->refuse("Keep at least one {$label} on.");
        }

        if (! $model::whereKey($id)->update($changes)) {
            $model::forgetCached(); // deleted behind our back

            abort(404);
        }

        $item = [...$before, ...$changes];
        $rows[$at] = $item;
        $model::putCached($rows);
        ActivityLog::record("{$log}.updated", 'user', $request->user()->id, (new $model)->forceFill(['id' => $id]),
            ['before' => array_intersect_key($before, $changes), 'after' => $changes], $request->ip());

        return response()->json(['item' => $item]);
    }

    /** issues.view / .add / .edit, or reasons.*: each kind has its own page of permissions (a cached check, 0 queries). */
    private function allow(Request $request, string $kind, string $action): void
    {
        abort_unless($request->user()->hasPermission(self::KINDS[$kind][4].'.'.$action), 403);
    }

    private function clean(string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', $name));
    }

    private function same(string $a, string $b): bool
    {
        return mb_strtolower($a) === mb_strtolower($b);
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }

    private function cold(): JsonResponse
    {
        return response()->json(['message' => 'The list was out of date. It has been refreshed: try again.', 'reload' => true], 409);
    }
}
